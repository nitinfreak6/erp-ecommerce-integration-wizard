<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->supportSubfolder();
        $this->keepRunningTransfersReserved();
    }

    /**
     * A transfer may take 15 minutes. If the queue offered it to a second worker sooner, that worker would mark it
     * as failed while it was still running. Set here so that it holds whatever the server's .env says.
     */
    private function keepRunningTransfersReserved(): void
    {
        config(['queue.connections.database.retry_after' => max((int) config('queue.connections.database.retry_after'), 960)]);
    }

    /**
     * When the site lives in a folder (APP_URL like https://example.com/erp-sync), Livewire (the admin sign-in and
     * pages) writes its two addresses without the folder, so the browser asks the main website for them.
     */
    private function supportSubfolder(): void
    {
        $folder = trim((string) parse_url((string) config('app.url'), PHP_URL_PATH), '/');
        if ($folder === '') {
            return;
        }

        config(['livewire.asset_url' => "/{$folder}/livewire/".(config('app.debug') ? 'livewire.js' : 'livewire.min.js')]);

        // This route only gives the browser its address. A request to /{folder}/livewire/update reaches the app as
        // /livewire/update (the web server takes the folder off), which Livewire's own route answers.
        Livewire::setUpdateRoute(fn ($handle) => Route::post("/{$folder}/livewire/update", $handle)
            ->middleware('web')
            ->name('subfolder.livewire.update'));
    }
}
