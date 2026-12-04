<?php

namespace Tests\Support;

use App\Connectors\ConnectorException;
use App\Connectors\Odoo\OdooClient;
use App\Connectors\Odoo\OdooConnector;
use ReflectionClass;

/**
 * A small in-memory stand-in for Odoo. Domains: ['field', 'in', [...]], ['field', '=', value], ['field', 'ilike', text]
 * (a row without that field passes) and a leading '|' for "either of the next two". A model that is not in the data
 * throws, like a model from an app that is not installed. Writes are recorded in $executed.
 */
class FakeOdoo extends OdooClient
{
    /** @var array<string,list<array<string,mixed>>> */
    public array $db = [];

    /** @var list<string> every model asked about, in order ("count:model" for counts) */
    public array $calls = [];

    /** @var array<string,array<string,mixed>> the options of the last search on each model (context, order...) */
    public array $options = [];

    /** @var array<string,list<string>> fields that exist on a model, for fields_get */
    public array $fields = ['product.template' => ['is_storable'], 'product.product' => ['is_storable']];

    /** @var array<string,list<string>> the choices of a selection field, keyed "model.field" */
    public array $selections = [];

    public string $serverVersion = '20.0';

    /** @var list<array{model:string,method:string,args:array<mixed>,kwargs:array<mixed>}> */
    public array $executed = [];

    /** When true, applying a stock count answers with an error (as a real Odoo does through XML-RPC). */
    public bool $applyFails = false;

    /** Runs when a stock count is applied, to change the fake stock like Odoo would. */
    public ?\Closure $onApply = null;

    private int $nextId = 100;

    public function __construct() {}

    /** @param array<string,list<array<string,mixed>>> $db */
    public static function connector(array $db, ?self &$fake = null): OdooConnector
    {
        $fake = new self();
        $fake->db = $db;

        $connector = new OdooConnector(['url' => 'https://x.test', 'db' => 'd', 'username' => 'u', 'api_key' => 'k']);
        $prop = (new ReflectionClass($connector))->getProperty('client');
        $prop->setValue($connector, $fake);

        return $connector;
    }

    public function executeKw(string $model, string $method, array $args = [], array $kwargs = []): mixed
    {
        $this->executed[] = compact('model', 'method', 'args', 'kwargs');

        return match ($method) {
            'fields_get' => $this->fieldsGet($model, (array) ($args[0] ?? [])),
            'create' => $this->nextId++,
            'action_apply_inventory' => $this->apply(),
            'message_post' => 55,
            default => null,
        };
    }

    /** @return array<string,array<string,mixed>> */
    private function fieldsGet(string $model, array $wanted): array
    {
        $out = [];
        foreach (array_intersect($wanted, $this->fields[$model] ?? []) as $field) {
            $choices = $this->selections["{$model}.{$field}"] ?? null;
            $out[$field] = $choices === null
                ? ['type' => 'boolean']
                : ['type' => 'selection', 'selection' => array_map(fn ($c) => [$c, ucfirst($c)], $choices)];
        }

        return $out;
    }

    public function uid(): int
    {
        return 2;
    }

    /** @return array<string,mixed> */
    public function version(): array
    {
        return ['server_version' => $this->serverVersion];
    }

    private function apply(): bool
    {
        if ($this->onApply) {
            ($this->onApply)();
        }
        if ($this->applyFails) {
            throw new ConnectorException('Odoo returned an error (stock.quant.action_apply_inventory).');
        }

        return true;
    }

    /** @return list<array{model:string,method:string,args:array<mixed>,kwargs:array<mixed>}> */
    public function executedWith(string $method, ?string $model = null): array
    {
        return array_values(array_filter($this->executed, fn ($e) => $e['method'] === $method && ($model === null || $e['model'] === $model)));
    }

    public function searchRead(string $model, array $domain, array $fields, array $options = []): array
    {
        $this->calls[] = $model;
        $this->options[$model] = $options;

        return array_slice(
            $this->matching($model, $domain),
            (int) ($options['offset'] ?? 0),
            isset($options['limit']) ? (int) $options['limit'] : null,
        );
    }

    public function searchCount(string $model, array $domain = []): int
    {
        $this->calls[] = 'count:'.$model;

        return count($this->matching($model, $domain));
    }

    /** @return list<array<string,mixed>> */
    private function matching(string $model, array $domain): array
    {
        if (! isset($this->db[$model])) {
            throw new ConnectorException('Odoo returned an error ('.$model.').');
        }

        return array_values(array_filter($this->db[$model], fn ($row) => $this->passes($row, $domain)));
    }

    private function passes(array $row, array $domain): bool
    {
        for ($i = 0, $n = count($domain); $i < $n;) {
            if ($domain[$i] === '|') {
                if (! ($this->clause($row, $domain[$i + 1]) || $this->clause($row, $domain[$i + 2]))) {
                    return false;
                }
                $i += 3;

                continue;
            }
            if (! $this->clause($row, $domain[$i])) {
                return false;
            }
            $i++;
        }

        return true;
    }

    private function clause(array $row, array $clause): bool
    {
        [$field, $op, $value] = $clause;
        if (! array_key_exists($field, $row)) {
            return true;
        }
        $v = $row[$field];
        // A many2one arrives as [id, "Name"]: compare on the id.
        if (is_array($v) && count($v) === 2 && isset($v[0]) && ! is_array($v[0]) && is_string($v[1])) {
            $v = $v[0];
        }

        return match ($op) {
            'in' => in_array($v, $value, true),
            '=' => $v === $value,
            'ilike' => stripos(strip_tags((string) $v), (string) $value) !== false,
            default => true,
        };
    }
}
