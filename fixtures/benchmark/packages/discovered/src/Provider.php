<?php
namespace Dpe\Fixture\Discovered;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;
final class Provider extends ServiceProvider { public function boot(): void { Route::get('/fixture/discovered', fn () => 'discovered'); } }
