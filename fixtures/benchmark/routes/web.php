<?php
use Illuminate\Support\Facades\Route;
use Dpe\Fixture\Direct\Service as Direct;
use Dpe\Fixture\Wrapper\Service as Wrapper;
Route::get('/fixture/direct', fn () => Direct::value());
Route::get('/fixture/wrapper', fn () => Wrapper::value());
Route::get('/fixture/dynamic', function () {
    $class = getenv('DPE_FIXTURE_CLASS');
    return $class ? $class::value() : 'disabled';
});
Route::get('/fixture/sideeffect', fn () => $GLOBALS['dpe_fixture_sideeffect'] ?? 'missing');
Route::get('/fixture/middleware', fn () => 'middleware')->middleware('fixture.marker');
Route::group(['prefix' => 'fixture/review', 'middleware' => 'fixture.review'], static function (): void {
    Route::get('grouped', fn () => 'grouped middleware');
});
Route::middleware('fixture.outer')->prefix('fixture/chain')->group(static function (): void {
    Route::get('nested', fn () => 'nested middleware');
});
Route::get('/fixture/legacy', fn () => 'legacy middleware')->middleware('fixture.legacy');
