<?php

use App\Http\Controllers\CategoryMatchController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\WizardController;
use App\Http\Middleware\EnsureVisitorSession;
use Illuminate\Support\Facades\Route;

Route::get('/', [WizardController::class, 'landing'])->name('wizard.landing');
Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');
Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');

// Sign in with an emailed link (visitors have no password).
Route::get('/login', [WizardController::class, 'loginForm'])->name('login');
Route::get('/unsubscribe/{lead}', [WizardController::class, 'unsubscribe'])->middleware('signed')->name('wizard.unsubscribe');
Route::post('/login', [WizardController::class, 'sendLoginLink'])->middleware('throttle:5,1')->name('login.link');
Route::get('/auth/magic/{user}', [WizardController::class, 'magic'])->middleware(['signed', 'throttle:20,1'])->name('auth.magic');
Route::get('/resume/{session}', [WizardController::class, 'resume'])->middleware(['signed', 'throttle:20,1'])->name('wizard.resume');

Route::middleware(EnsureVisitorSession::class)->prefix('sync')->group(function () {
    Route::get('/', [WizardController::class, 'start'])->name('wizard.start');
    Route::post('/', [WizardController::class, 'storeStart'])->middleware('throttle:30,1')->name('wizard.store');
    Route::post('/waitlist', [WizardController::class, 'storeWaitlist'])->middleware('throttle:10,1')->name('wizard.waitlist');

    Route::get('/{session}', [WizardController::class, 'show'])->name('wizard.show');
    Route::get('/{session}/step/{step}', [WizardController::class, 'step'])->whereNumber('step')->name('wizard.step');
    Route::post('/{session}/step/2', [WizardController::class, 'submitContact'])->middleware('throttle:20,1')->name('wizard.contact');
    Route::post('/{session}/step/{step}/connect', [WizardController::class, 'connect'])->whereNumber('step')->middleware('throttle:15,1')->name('wizard.connect');
    Route::post('/{session}/help', [WizardController::class, 'requestHelp'])->middleware('throttle:5,1')->name('wizard.help');
    Route::post('/{session}/step/5', [TransferController::class, 'saveSelection'])->middleware('throttle:20,1')->name('wizard.select');
    Route::get('/{session}/step/5/categories', [CategoryMatchController::class, 'show'])->name('wizard.categories');
    Route::post('/{session}/step/5/categories', [CategoryMatchController::class, 'save'])->middleware('throttle:20,1')->name('wizard.categories.save');
    Route::get('/{session}/categories/search', [CategoryMatchController::class, 'search'])->middleware('throttle:60,1')->name('wizard.categories.search');
    Route::post('/{session}/more', [TransferController::class, 'contactForMore'])->middleware('throttle:5,1')->name('wizard.more');
    Route::post('/{session}/step/6/dry-run', [TransferController::class, 'dryRun'])->middleware('throttle:6,1')->name('wizard.dryrun');
    Route::post('/{session}/step/6/run', [TransferController::class, 'run'])->middleware('throttle:6,1')->name('wizard.run');
    Route::get('/{session}/report.csv', [TransferController::class, 'downloadReport'])->name('wizard.report');
    Route::post('/{session}/report/email', [TransferController::class, 'emailReport'])->middleware('throttle:3,1')->name('wizard.report.email');
    Route::post('/{session}/contact-sales', [TransferController::class, 'contactSales'])->middleware('throttle:5,1')->name('wizard.sales');
    Route::post('/{session}/finish', [TransferController::class, 'finish'])->middleware('throttle:6,1')->name('wizard.finish');
});
