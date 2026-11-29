<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InscritosPdfController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::livewire('/', 'home-page')->name('home');
Route::livewire('/eventos/{id}', 'event-show')->name('events.show');

// `verified` saiu: o model User não implementa MustVerifyEmail, então o
// middleware passava direto. Ficava parecendo uma proteção que não existia.
Route::get('/dashboard', DashboardController::class)
    ->middleware('auth')
    ->name('dashboard');

Route::middleware('auth')->group(function () {
    // Lista de inscritos do congresso, para assinatura. Só a diretoria: a
    // autorização é conferida no controller (`is_admin`).
    Route::get('/eventos/{event}/inscritos.pdf', InscritosPdfController::class)
        ->name('eventos.inscritos.pdf');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
