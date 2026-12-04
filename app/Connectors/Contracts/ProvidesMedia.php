<?php

namespace App\Connectors\Contracts;

/**
 * A source that can hand over the picture files of its products. A product record only lists them
 * ('media' => [['ref' => ..., 'alt' => ...], ['video' => url]], 'variant_media' => ['ref' => ...]),
 * so a file is downloaded only when a product is really being created.
 */
interface ProvidesMedia
{
    /**
     * One picture, or null when it is gone or is not a kind of picture that can be copied.
     *
     * @return array{filename:string,mime:string,bytes:string}|null
     */
    public function mediaFile(string $ref): ?array;
}
