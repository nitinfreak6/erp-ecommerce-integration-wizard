<?php

namespace App\Connectors;

use App\Connectors\Contracts\Connector;

/** Builds a connector for a platform slug from config/connectors.php. */
class ConnectorManager
{
    /** @return array<string,array<string,mixed>> */
    public function platforms(): array
    {
        return config('connectors.platforms', []);
    }

    public function has(string $slug): bool
    {
        return isset($this->platforms()[$slug]);
    }

    /** True when a working connector class exists for this platform. */
    public function isImplemented(string $slug): bool
    {
        $class = $this->platforms()[$slug]['connector'] ?? null;

        return $class !== null && class_exists($class);
    }

    /**
     * What a platform's connector can really do, straight from the connector so it cannot drift from the truth.
     * Null when there is no connector yet.
     *
     * @return array{read:list<string>,write:list<string>}|null
     */
    public function capabilities(string $slug): ?array
    {
        if (! $this->isImplemented($slug)) {
            return null;
        }

        $connector = $this->make($slug, []);

        return ['read' => array_values($connector->readableEntities()), 'write' => array_values($connector->writableEntities())];
    }

    /**
     * What can really move from one platform to another: what the source can read
     * and the target can write. Platforms without a connector fall back to what
     * the platform row says, so the waitlist flow still works.
     *
     * @return list<string>
     */
    public function transferable(string $sourceSlug, string $targetSlug, array $fallback = []): array
    {
        if (! $this->isImplemented($sourceSlug) || ! $this->isImplemented($targetSlug)) {
            return $fallback;
        }

        return array_values(array_intersect(
            $this->make($sourceSlug, [])->readableEntities(),
            $this->make($targetSlug, [])->writableEntities(),
        ));
    }

    /** @return list<array{key:string,label:string,type:string,help?:string,required?:bool}> */
    public function credentialFields(string $slug): array
    {
        /** @var class-string<Connector> $class */
        $class = $this->classFor($slug);

        return $class::credentialFields();
    }

    /**
     * @param  array<string,mixed>  $credentials
     * @param  array<string,mixed>  $context  role (source|target) and entities, for connectors that check permissions
     */
    public function make(string $slug, array $credentials, array $context = []): Connector
    {
        $class = $this->classFor($slug);

        return new $class($credentials, $context);
    }

    private function classFor(string $slug): string
    {
        if (! $this->isImplemented($slug)) {
            throw new ConnectorException("The {$slug} connector is not available yet.");
        }

        return $this->platforms()[$slug]['connector'];
    }
}
