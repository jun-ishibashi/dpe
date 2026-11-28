<?php
namespace Dpe\Fixture\Disabled;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;
final class Provider extends ServiceProvider { public function boot(): void { Route::get('/fixture/disabled', fn () => 'disabled'); } }
