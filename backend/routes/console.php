<?php

use Illuminate\Support\Facades\Schedule;

// En Vercel no hay schedule:run: el respaldo diario lo programa vercel.json (Vercel Cron →
// /api/cron/respaldo). Esta tarea sirve si la aplicación corre en un servidor con cron.
Schedule::command('respaldo:crear')->dailyAt('02:30')->withoutOverlapping()->onOneServer();
