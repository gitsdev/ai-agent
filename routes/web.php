<?php

use App\Livewire\Ai;
use App\Livewire\Companies;
use App\Livewire\Contacts;
use App\Livewire\Imports;
use App\Livewire\LeadLists;
use App\Livewire\Sources;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::view('dashboard', 'dashboard')
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('lead-lists', LeadLists\Index::class)->name('lead-lists.index');
    Route::get('lead-lists/create', LeadLists\Edit::class)->name('lead-lists.create');
    Route::get('lead-lists/{leadList}', LeadLists\Show::class)->name('lead-lists.show');
    Route::get('lead-lists/{leadList}/edit', LeadLists\Edit::class)->name('lead-lists.edit');

    Route::get('companies', Companies\Index::class)->name('companies.index');
    Route::get('companies/create', Companies\Edit::class)->name('companies.create');
    Route::get('companies/{company}', Companies\Show::class)->name('companies.show');
    Route::get('companies/{company}/edit', Companies\Edit::class)->name('companies.edit');

    Route::get('contacts', Contacts\Index::class)->name('contacts.index');
    Route::get('contacts/{contact}', Contacts\Edit::class)->name('contacts.edit');

    Route::get('imports', Imports\Index::class)->name('imports.index');
    Route::get('imports/create', Imports\Create::class)->name('imports.create');
    Route::get('imports/{import}', Imports\Show::class)->name('imports.show');

    Route::get('sources', Sources\Index::class)->middleware('permission:sources.manage')->name('sources.index');

    Route::get('ai', Ai\Usage::class)->middleware('permission:ai.usage.view')->name('ai.usage');
    Route::get('ai/settings', Ai\Settings::class)->middleware('permission:ai.budget.manage')->name('ai.settings');
});

require __DIR__.'/auth.php';
