<?php

namespace App\Connectors\Shopify;

use App\Connectors\Contracts\ProvidesMedia;
use App\Connectors\ConnectorException;
use Illuminate\Support\Facades\Http;

/**
 * Everything a new Shopify product gets beyond its title, SKU and price: pictures, shipping details, tags,
 * notes, and whether it goes live. A product that is published in the source is published here too; every
 * other product arrives as a draft.
 */
trait WritesProductDetails
{
    private const MAX_PICTURES = 20;

    private const PUBLISH_SCOPES = ['read_publications', 'write_publications'];

    private const PUBLISH_PERMISSION = 'the app behind your access token needs the read_publications and write_publications permissions';

    private ?ProvidesMedia $pictures = null;

    /** @var array<string,string> source_ref => what to tell the visitor about the created record */
    private array $recordNotes = [];

    public function useMediaFrom(ProvidesMedia $source): void
    {
        $this->pictures = $source;
    }

    public function takeNote(string $sourceRef): ?string
    {
        $note = $this->recordNotes[$sourceRef] ?? null;
        unset($this->recordNotes[$sourceRef]);

        return $note;
    }

    private function goesLive(array $record): bool
    {
        return ($record['published'] ?? null) === true && config('connectors.shopify.publish_when_published', true);
    }

    /**
     * Says in the dry run which new products will be visible to shoppers.
     *
     * @param  list<array<string,mixed>>  $records
     * @param  array<string,array<string,mixed>>  $plan
     * @return array<string,array<string,mixed>>
     */
    private function announcePublishing(array $records, array $plan): array
    {
        $live = array_filter($records, fn ($r) => ($plan[(string) $r['source_ref']]['action'] ?? null) === 'create' && $this->goesLive($r));
        if ($live === []) {
            return $plan;
        }

        $host = $this->host();
        $granted = $this->grantedScopes($this->http($host), $host);
        $allowed = array_filter(self::PUBLISH_SCOPES, fn ($scope) => ! $this->has($granted, $scope)) === [];
        foreach ($live as $r) {
            $plan[(string) $r['source_ref']]['add_note'] = $allowed
                ? 'Published in your source, so it will be published on your Shopify Online Store and shoppers can see it.'
                : 'Published in your source. It will be set to Active, but it cannot be added to your Online Store: '.self::PUBLISH_PERMISSION.'.';
        }

        return $plan;
    }

    /** The parts of a ProductSetInput that describe the product as a whole. */
    private function productDetailsInput(array $r, array $mapping = []): array
    {
        $html = $r['description_html'] ?? (filled($r['description'] ?? null) ? nl2br(e($r['description'])) : null);
        $seo = array_filter(['title' => $r['seo_title'] ?? null, 'description' => $r['seo_description'] ?? null], fn ($v) => filled($v));

        return array_filter([
            'descriptionHtml' => $html,
            'productType' => $r['category'] ?? null,
            // Shopify's own category, only when the visitor matched one.
            'category' => $this->matchedCategory($r, $mapping)['id'] ?? null,
            // Without one, Shopify puts the shop's own name here.
            'vendor' => filled($r['vendor'] ?? null) ? mb_substr((string) $r['vendor'], 0, 255) : null,
            // Only what the source already shows to shoppers goes live: a transfer must not publish anything else.
            'status' => $this->goesLive($r) ? 'ACTIVE' : config('connectors.shopify.product_status', 'DRAFT'),
            'tags' => ! empty($r['tags']) ? array_values($r['tags']) : null,
            'seo' => $seo === [] ? null : $seo,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** What Shopify has no box for is kept in metafields, which only the shop's team sees. */
    private function metafields(array $r, bool $withVolume, bool $withNotes): array
    {
        $out = [];
        $add = function (string $key, string $type, string $value) use (&$out) {
            $out[] = ['namespace' => 'sync_wizard', 'key' => $key, 'type' => $type, 'value' => $value];
        };
        if ($withVolume && ! empty($r['volume']['value'])) {
            $add('volume', 'volume', (string) json_encode(['value' => (float) $r['volume']['value'], 'unit' => $r['volume']['unit']]));
        }
        if ($withNotes) {
            foreach ((array) ($r['details'] ?? []) as $key => $value) {
                $key === 'delivery_time_days'
                    ? $add($key, 'number_integer', (string) (int) $value)
                    : $add($key, 'multi_line_text_field', mb_substr((string) $value, 0, 5000));
            }
        }

        return $out;
    }

    /** The tariff code as Shopify takes it (6 to 13 digits), or null when it is not one. */
    private function tariffCode(array $r): ?string
    {
        $digits = preg_replace('/[\s.\-]/', '', (string) ($r['hs_code'] ?? ''));

        return preg_match('/^\d{6,13}$/', $digits) ? $digits : null;
    }

    /**
     * Uploads the pictures of these records, each one once.
     *
     * @param  list<array<string,mixed>>  $records
     * @return array{0:list<array<string,string>>,1:array<string,array<string,string>>,2:list<string>} the product's files,
     *         the file of a variant by source_ref, and what could not be copied
     */
    private function productFiles(array $records): array
    {
        $files = $byVariant = $problems = [];
        $same = [];   // a picture's content => the key it was first copied under
        $add = function (array $item, string $name) use (&$files, &$same, &$problems): ?array {
            $key = $item['ref'] ?? $item['video'] ?? '';
            if ($key === '') {
                return null;
            }
            if (array_key_exists($key, $files)) {
                return $files[$key];
            }
            if (count($files) >= self::MAX_PICTURES) {
                $problems[] = 'Only the first '.self::MAX_PICTURES.' pictures were copied.';

                return null;
            }
            $alt = mb_substr((string) (($item['alt'] ?? '') ?: $name), 0, 500);

            if (isset($item['video'])) {
                if (! preg_match('#^https://(www\.)?(youtube\.com|youtu\.be|vimeo\.com)/#i', $item['video'])) {
                    $problems[] = 'A video was not copied: Shopify takes YouTube and Vimeo links only.';

                    return null;
                }

                return $files[$key] = ['originalSource' => $item['video'], 'contentType' => 'EXTERNAL_VIDEO', 'alt' => $alt];
            }

            if ($this->pictures === null) {
                return null;
            }
            try {
                $file = $this->pictures->mediaFile($key);
                if ($file === null) {
                    $problems[] = 'A picture was not copied: it could not be read, or it is not a JPG, PNG, GIF or WEBP file.';

                    return null;
                }
                // Odoo often holds the main picture a second time among the extra media: the shop gets it once.
                $content = hash('sha256', $file['bytes']);
                if (isset($same[$content])) {
                    return $files[$same[$content]];
                }

                $uploaded = ['originalSource' => $this->uploadPicture($file), 'contentType' => 'IMAGE', 'alt' => $alt];
                $same[$content] = $key;

                return $files[$key] = $uploaded;
            } catch (ConnectorException $e) {
                $problems[] = 'A picture was not copied: '.$e->getMessage();

                return null;
            } catch (\Throwable $e) {
                report($e);
                $problems[] = 'A picture was not copied.';

                return null;
            }
        };

        foreach ($records as $r) {
            foreach ((array) ($r['media'] ?? []) as $item) {
                // Pictures of the whole product are described by the product's name, not one variant's.
                $add($item, (string) ($r['group']['title'] ?? $r['name'] ?? ''));
            }
        }
        foreach ($records as $r) {
            if (isset($r['variant_media']) && ($file = $add($r['variant_media'], (string) ($r['name'] ?? '')))) {
                $byVariant[(string) $r['source_ref']] = $file;
            }
        }

        return [array_values($files), $byVariant, array_values(array_unique($problems))];
    }

    /**
     * Sends a picture to the upload address Shopify hands out, and returns the address to create it from.
     * The access token is never sent there.
     *
     * @param  array{filename:string,mime:string,bytes:string}  $file
     */
    private function uploadPicture(array $file): string
    {
        $data = $this->gql(<<<'GQL'
            mutation ($input: [StagedUploadInput!]!) {
              stagedUploadsCreate(input: $input) {
                stagedTargets { url resourceUrl parameters { name value } }
                userErrors { field message }
              }
            }
            GQL, ['input' => [[
                'resource' => 'IMAGE', 'filename' => $file['filename'], 'mimeType' => $file['mime'],
                'httpMethod' => 'POST', 'fileSize' => (string) strlen($file['bytes']),
            ]]])['stagedUploadsCreate'] ?? [];
        $this->throwUserErrors($data);

        $slot = $data['stagedTargets'][0] ?? [];
        $url = (string) ($slot['url'] ?? '');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! preg_match('/(^|\.)(googleapis\.com|shopify\.com|shopifycloud\.com|amazonaws\.com)$/', $host)) {
            throw new ConnectorException('Shopify did not give a usable upload address.');
        }

        $parts = array_map(fn ($p) => ['name' => (string) $p['name'], 'contents' => (string) $p['value']], (array) ($slot['parameters'] ?? []));
        $parts[] = ['name' => 'file', 'contents' => $file['bytes'], 'filename' => $file['filename'], 'headers' => ['Content-Type' => $file['mime']]];
        $sent = Http::asMultipart()->withoutRedirecting()->timeout(60)->connectTimeout(10)->post($url, $parts);
        if (! $sent->successful()) {
            throw new ConnectorException('Shopify did not accept the upload ('.$sent->status().').');
        }

        return (string) $slot['resourceUrl'];
    }

    /**
     * Creates one product in a single call, then publishes it if the source shows it to shoppers. If Shopify
     * refuses the product because of its pictures, it is created without them and the visitor is told.
     *
     * @param  list<array<string,mixed>>  $records  the record, or the variants of one product
     * @param  array<string,mixed>  $input  a ProductSetInput without files
     * @param  array<string,array<string,string>>  $variantFiles
     * @param  list<string>  $problems
     * @return array<string,mixed> the created product
     */
    private function saveProduct(array $records, array $input, array $files, array $variantFiles, array $problems): array
    {
        $send = function (array $input): array {
            return $this->gql(<<<'GQL'
                mutation ($input: ProductSetInput!) {
                  productSet(input: $input, synchronous: true) {
                    product { id variants(first: 250) { nodes { id sku inventoryItem { id tracked } } } }
                    userErrors { field message }
                  }
                }
                GQL, ['input' => $input])['productSet'] ?? [];
        };

        $withFiles = $input;
        if ($files !== []) {
            $withFiles['files'] = $files;
            foreach ($records as $i => $r) {
                if (isset($variantFiles[(string) $r['source_ref']])) {
                    $withFiles['variants'][$i]['file'] = $variantFiles[(string) $r['source_ref']];
                }
            }
        }

        $data = $send($withFiles);
        $refused = (array) ($data['userErrors'] ?? []);
        if ($files !== [] && $refused !== [] && preg_match('/file|media|image|video/i', (string) json_encode($refused))) {
            $problems[] = 'The pictures were not copied: '.($refused[0]['message'] ?? 'Shopify refused them.');
            $data = $send($input);
        }
        $this->throwUserErrors($data);
        $product = (array) ($data['product'] ?? []);

        $note = [];
        if ($this->goesLive($records[0])) {
            $note[] = $this->publish((string) ($product['id'] ?? ''));
        }
        foreach ($records as $r) {
            $own = $note;
            if (filled($r['hs_code'] ?? null) && $this->tariffCode($r) === null) {
                $own[] = 'The HS code was not copied: Shopify takes 6 to 13 digits.';
            }
            $own = array_merge($own, $problems);
            if ($own !== []) {
                $this->recordNotes[(string) $r['source_ref']] = implode(' ', $own);
            }
        }

        return $product;
    }

    /** Puts an Active product on the Online Store. A failure never loses the product; it is reported. */
    private function publish(string $productId): string
    {
        try {
            $channels = $this->gql('{ publications(first: 25) { nodes { id name catalog { title } } } }')['publications']['nodes'] ?? [];
            $store = null;
            foreach ($channels as $c) {
                if (stripos(($c['name'] ?? '').' '.($c['catalog']['title'] ?? ''), 'online store') !== false) {
                    $store = (string) $c['id'];
                }
            }
            if ($store === null) {
                return 'Set to Active, but this shop has no Online Store sales channel to publish it on.';
            }

            $data = $this->gql(<<<'GQL'
                mutation ($id: ID!, $input: [PublicationInput!]!) {
                  publishablePublish(id: $id, input: $input) { userErrors { field message } }
                }
                GQL, ['id' => $productId, 'input' => [['publicationId' => $store]]])['publishablePublish'] ?? [];
            $this->throwUserErrors($data);

            return 'Published on your Shopify Online Store, as it is in your source.';
        } catch (ConnectorException $e) {
            return str_contains(strtolower($e->getMessage()), 'permission') || str_contains(strtolower($e->getMessage()), 'access')
                ? 'Set to Active, but not added to your Online Store: '.self::PUBLISH_PERMISSION.'.'
                : 'Set to Active, but not added to your Online Store: '.$e->getMessage();
        }
    }
}
