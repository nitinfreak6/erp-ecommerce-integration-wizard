<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Blade does not read a directive that touches a letter before it ("yet@if"): it is printed as text. */
class ViewSyntaxTest extends TestCase
{
    public function test_no_directive_is_glued_to_the_word_before_it(): void
    {
        $bad = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));

        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            foreach (file($file->getPathname()) as $n => $line) {
                if (preg_match('/[A-Za-z0-9]@(if|endif|else|elseif|unless|endunless|foreach|endforeach|forelse|endforelse|isset|endisset|auth|endauth|guest|endguest)\b/', $line)
                    && ! preg_match('/[A-Za-z0-9._-]+@[A-Za-z0-9.-]+\.[a-z]{2,}/i', $line)) {   // an email address is fine
                    $bad[] = str_replace(resource_path('views').DIRECTORY_SEPARATOR, '', $file->getPathname()).':'.($n + 1);
                }
            }
        }

        $this->assertSame([], $bad, 'a Blade directive printed as text: '.implode(', ', $bad));
    }
}
