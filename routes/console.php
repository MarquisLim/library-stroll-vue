<?php

use App\Services\Search\AssistantProfiles;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('ai:assistant-config', function () {
    $profiles = app(AssistantProfiles::class);
    $this->line(json_encode([
        'server_preset' => config('ai.assistant_preset'),
        'ai_enabled' => config('ai.enabled'),
        'assistant_enabled' => config('ai.assistant_enabled'),
        'contextual_turns_enabled' => config('ai.assistant_dialogue_v2_enabled'),
        'search_profiles' => $profiles->availableIds('search'),
        'answer_modes' => $profiles->availableIds('answer'),
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
})->purpose('Show the effective assistant preset and enabled profile IDs');

Schedule::command('ai:reconcile --limit=25')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->when(fn () => config('ai.enabled'));

Schedule::command('ai:replay-cleanups --apply --limit=25')
    ->everyThirtyMinutes()
    ->withoutOverlapping(30)
    ->when(fn () => config('ai.enabled') && config('ai.cleanup_replay_enabled'));

Schedule::command('ai:prune-assistant --apply')
    ->hourly()
    ->withoutOverlapping(60)
    ->when(fn () => config('ai.assistant_history.retention_days') > 0 || config('ai.prune_expired_proposals'));
