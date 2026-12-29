<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Riscansione di SharePoint ogni 7 ore (00:00, 07:00, 14:00, 21:00 ora di Roma), poi lettura dei documenti nuovi (massimo 15 per
// esecuzione, per contenere il costo dell'AI). Il cron di sistema lancia schedule:run a ogni ora piena, quindi gli orari sono sempre :00.
Schedule::command('sharepoint:realign --commit')
    ->cron('0 */7 * * *')
    ->timezone('Europe/Rome')
    ->withoutOverlapping()
    ->then(function () {
        if (config('sharepoint_import.read_documents')) {
            Artisan::call('sharepoint:read-documents', ['--commit' => true, '--limit' => 15]);
        }
    });

// Ogni notte alle 03:00 (ora di Roma): import dei documenti per cliente di MediaAiSync, poi lettura con le regex dei documenti
// delle pratiche in lavorazione (deliberate, non erogate). Nessuna AI: i campi vuoti di pratiches e clients vengono compilati e nulla viene sovrascritto.
Schedule::command('sharepoint:import-client-media --commit')
    ->dailyAt('03:00')
    ->timezone('Europe/Rome')
    ->withoutOverlapping()
    ->then(function () {
        Artisan::call('sharepoint:read-practice-documents', ['--commit' => true]);
    });
