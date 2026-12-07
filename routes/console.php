<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('face:reset {employee_id}', function (string $employee_id) {
    $id = strtoupper($employee_id);
    $deleted = \Illuminate\Support\Facades\DB::table('face_embeddings')->where('employee_id', $id)->delete();
    $this->info("Removed {$deleted} face embedding(s) for {$id}.");
})->purpose('Reset an employee\'s registered face');
