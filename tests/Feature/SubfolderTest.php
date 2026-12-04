<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Tests\TestCase;

/** The live site runs in a folder of the company website, for example https://example.com/erp-sync. */
class SubfolderTest extends TestCase
{
    public function test_livewire_addresses_include_the_folder_the_site_lives_in(): void
    {
        config(['app.url' => 'https://example.com/erp-sync', 'app.debug' => false]);
        (new AppServiceProvider($this->app))->boot();

        $this->assertSame('/erp-sync/livewire/update', app('livewire')->getUpdateUri());
        $this->assertSame('/erp-sync/livewire/livewire.min.js', config('livewire.asset_url'));
    }

    public function test_a_site_at_the_top_of_its_address_is_left_alone(): void
    {
        config(['app.url' => 'http://127.0.0.1:8000']);
        (new AppServiceProvider($this->app))->boot();

        $this->assertSame('/livewire/update', app('livewire')->getUpdateUri());
        $this->assertNull(config('livewire.asset_url'));
    }

    public function test_the_fonts_are_found_from_wherever_the_styles_are_served(): void
    {
        $css = file_get_contents(resource_path('css/app.css'));

        $this->assertStringNotContainsString("url('/", $css, 'a path from the top of the website breaks in a folder');
        $this->assertStringContainsString("url('../../fonts/HurmeGeometricSans3-Bold.woff2')", $css);
    }
}
