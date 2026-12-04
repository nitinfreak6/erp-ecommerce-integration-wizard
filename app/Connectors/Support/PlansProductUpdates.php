<?php

namespace App\Connectors\Support;

use Illuminate\Support\Str;

/**
 * The rules every target follows when it updates products it already has, so that they cannot differ between
 * platforms: only a product that is certainly the one meant is changed; an empty value in the source changes
 * nothing; a product with several options is changed as a whole only when all of it comes from one source product.
 *
 * The target says what it holds (heldProducts) and which of its fields differ (productChanges, variantChanges).
 * What is compared is always what that target's create() would send, so a product that has just been created
 * does not look changed.
 */
trait PlansProductUpdates
{
    /**
     * Every product in the target with one of these SKUs.
     *
     * @param  list<string>  $skus
     * @return array<string,list<array{product_id:string,variant_id:string,options:int,title:string,raw:mixed}>> by
     *         lower-case SKU; options is how many variants the product it belongs to has, title that product's name
     */
    abstract protected function heldProducts(array $skus): array;

    /** The target's name, for messages. */
    abstract protected function platformName(): string;

    /**
     * What belongs to the product as a whole.
     *
     * @return array{0:array<string,mixed>,1:list<array{label:string,from:string,to:string}>} what to send, and what to show
     */
    abstract protected function productChanges(array $record, array $held, string $title, array $mapping): array;

    /**
     * What belongs to the one SKU.
     *
     * @return array{0:array<string,mixed>,1:list<array{label:string,from:string,to:string}>,2?:?string} the third is
     *         something the visitor should know, such as a difference this platform cannot change here
     */
    abstract protected function variantChanges(array $record, array $held): array;

    public function planUpdates(array $records, array $plan, array $mapping = []): array
    {
        $wanted = array_values(array_filter($records, fn ($r) => $plan[(string) $r['source_ref']]['exists'] ?? false));
        if ($wanted === []) {
            return $plan;
        }
        $platform = $this->platformName();
        $found = $this->heldProducts(array_map(fn ($r) => trim((string) $r['sku']), $wanted));
        $inSource = array_count_values(array_map(fn ($r) => strtolower(trim((string) ($r['sku'] ?? ''))), $records));

        // Which records point at which product, to know whether they may change it as a whole.
        $sharing = [];
        foreach ($wanted as $r) {
            $matches = $found[strtolower(trim((string) $r['sku']))] ?? [];
            if (count($matches) === 1) {
                $sharing[$matches[0]['product_id']][] = Variants::groupOf($r)['ref'] ?? 'alone:'.$r['source_ref'];
            }
        }

        $done = [];   // product id => its own fields have been planned
        foreach ($wanted as $r) {
            $ref = (string) $r['source_ref'];
            $sku = strtolower(trim((string) $r['sku']));
            $matches = $found[$sku] ?? [];

            // When it is not certain which product is meant, nothing is changed and the visitor is told.
            $doubt = match (true) {
                ($inSource[$sku] ?? 0) > 1 => 'Not updated: this SKU is used more than once in your source, so we cannot tell which one is right.',
                count($matches) > 1 => "Not updated: more than one product in {$platform} has this SKU, so we did not change any of them.",
                $matches === [] => "Not updated: {$platform} did not return the product with this SKU. It may be archived. Check it there, then try again.",
                default => null,
            };
            if ($doubt !== null) {
                $plan[$ref] = ['action' => 'skip', 'reason' => $doubt, 'warn' => true];

                continue;
            }

            $held = $matches[0];
            $group = Variants::groupOf($r);
            $options = max(1, (int) $held['options']);
            $whole = $options === 1 || ($group !== null && $options <= (int) $group['size'] && count(array_unique($sharing[$held['product_id']])) === 1);

            $changes = [];
            $product = [];
            if ($whole && ! isset($done[$held['product_id']])) {
                $done[$held['product_id']] = true;
                // A product that already has the source product's own name keeps it, even when only one of its
                // options is left there: "Tee" must not become "Tee - Red".
                $own = $group !== null && trim(html_entity_decode((string) $held['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) === trim((string) $group['title']);
                $title = $options > 1 || $own ? (string) $group['title'] : (string) $r['name'];
                [$product, $changes] = $this->productChanges($r, $held, $title, $mapping);
            }
            $result = $this->variantChanges($r, $held);
            [$variant, $own] = $result;
            $changes = array_merge($changes, $own);

            $notes = array_filter([
                $whole ? null : "Details shared by the whole product were left as they are: in {$platform} this SKU is one option of a product with other options.",
                $result[2] ?? null,
            ]);
            $note = $notes === [] ? null : implode(' ', $notes);

            $plan[$ref] = $changes === []
                ? ['action' => 'skip', 'reason' => trim('A product with this SKU already exists, and there is nothing to change. '.$note)]
                : ['action' => 'update', 'reason' => $note, 'changes' => $changes,
                    'apply' => ['product_id' => $held['product_id'], 'variant_id' => $held['variant_id'], 'options' => $options, 'product' => $product, 'variant' => $variant]];
        }

        return $plan;
    }

    /** @return array{label:string,from:string,to:string} */
    private function changed(string $label, string $from, string $to): array
    {
        return ['label' => $label, 'from' => trim($from) === '' ? '(empty)' : Str::limit(trim($from), 120), 'to' => Str::limit(trim($to), 120)];
    }

    /** A name, when the source has one and it differs. */
    private function nameChange(string $wanted, string $current): ?array
    {
        $wanted = trim($wanted);
        $current = trim(html_entity_decode($current, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $wanted === '' || $wanted === $current ? null : $this->changed('Name', $current, $wanted);
    }

    /**
     * A description, when the source has one and it says something else. Layout alone is not a change, because
     * platforms store the same text in different ways. Links and pictures are compared only when the source sends
     * formatted text: plain text cannot say anything about them.
     *
     * @param  string  $wanted  what create() would send
     */
    private function descriptionChange(string $wanted, string $current, bool $formatted = false): ?array
    {
        $words = $this->wordsOf($wanted);
        if ($words === '') {
            return null;
        }
        $held = $this->wordsOf($current);
        $sameWords = preg_replace('/\s+/u', '', $words) === preg_replace('/\s+/u', '', $held);
        if ($sameWords && (! $formatted || $this->linksIn($wanted) === $this->linksIn($current))) {
            return null;
        }
        $change = $this->changed('Description', Str::limit($held, 60), Str::limit($words, 60));

        return $sameWords ? ['to' => 'the same words with different links or pictures'] + $change : $change;
    }

    private function priceChange(mixed $wanted, mixed $current): ?array
    {
        $wanted = (float) $wanted;
        $current = (float) $current;

        return $wanted <= 0 || abs($wanted - $current) < 0.005 ? null
            : $this->changed('Price', number_format($current, 2, '.', ''), number_format($wanted, 2, '.', ''));
    }

    private function barcodeChange(mixed $wanted, mixed $current): ?array
    {
        $wanted = trim((string) $wanted);
        $current = is_string($current) || is_numeric($current) ? trim((string) $current) : '';
        if ($wanted === '' || $wanted === $current) {
            return null;
        }
        // Some platforms keep only the digits of a barcode (WooCommerce does). The same digits, with one side
        // holding nothing else, is that trimming and not a new barcode: copying it back would take the letters away.
        $digits = fn (string $code) => (string) preg_replace('/\D/', '', $code);
        if ($digits($wanted) !== '' && $digits($wanted) === $digits($current) && ($wanted === $digits($wanted) || $current === $digits($current))) {
            return null;
        }

        return $this->changed('Barcode', $current, $wanted);
    }

    /** Weights in kilograms. */
    private function weightChange(mixed $wanted, float $current): ?array
    {
        $wanted = (float) $wanted;
        if ($wanted <= 0 || abs($wanted - $current) < 0.001) {
            return null;
        }
        // Odoo keeps weights to two decimals. One weight being the other rounded like that is the same weight:
        // otherwise it would look changed on every run, or the rounded figure would replace the exact one.
        $rounded = fn (float $a, float $b) => abs(round($a, 2) - $b) < 0.000001;
        if ($current > 0 && ($rounded($wanted, $current) || $rounded($current, $wanted))) {
            return null;
        }
        $shown = fn (float $kg) => $kg > 0 ? rtrim(rtrim(number_format($kg, 3, '.', ''), '0'), '.').' kg' : '';

        return $this->changed('Weight', $shown($current), $shown($wanted));
    }

    /** The words a reader would see. */
    private function wordsOf(string $html): string
    {
        $spaced = preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr|/td)\b[^>]*>#i', '$0 ', $html);

        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags((string) $spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @return list<string> where the links and pictures of a text lead */
    private function linksIn(string $html): array
    {
        preg_match_all('/\b(?:href|src)\s*=\s*["\']([^"\']+)["\']/i', $html, $links);

        return array_values(array_map(fn ($u) => html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $links[1]));
    }
}
