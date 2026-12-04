<?php

namespace App\Connectors\Contracts;

/** A target that copies product pictures, and says what happened to each record it created. */
interface AcceptsMedia
{
    public function useMediaFrom(ProvidesMedia $source): void;

    /** What the visitor should know about a record that was just created (published, a picture missing...), once. */
    public function takeNote(string $sourceRef): ?string;
}
