<?php

namespace Tests\Feature\DemoCompany;

use App\Services\DemoCompany\DemoStepFailed;
use App\Services\DemoCompany\InternalFormClient;
use Illuminate\Support\Facades\Route;

/**
 * The ways the app's screens refuse a form, besides a 422: a redirect with a fail message, a
 * toastr error, and an inline endpoint answering {"status": false}. Each one must stop the demo
 * build, and an accepted form must not.
 */
class DemoCompanyFormClientTest extends DemoCompanyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The probe routes are not in RoutePermissionMap; the tests deny unmapped routes.
        config(['permissions.unmapped' => 'allow']);

        Route::middleware('web')->group(function () {
            Route::post('/demo-client-probe/fail', fn () => redirect('/')->with('fail', 'The limit is used up.'))->name('demo.probe.fail');
            Route::post('/demo-client-probe/toastr', function () {
                toastr()->error('Row not found');

                return redirect('/');
            })->name('demo.probe.toastr');
            Route::post('/demo-client-probe/status-false', fn () => response()->json(['status' => false, 'message' => 'Not allowed']))->name('demo.probe.status');
            Route::post('/demo-client-probe/ok', fn () => redirect('/')->with('success', 'Saved'))->name('demo.probe.ok');
        });
        app('router')->getRoutes()->refreshNameLookups();
    }

    private function client(): InternalFormClient
    {
        $client = app(InternalFormClient::class);
        $client->actAs($this->makeOwner());

        return $client;
    }

    public function test_a_redirect_with_a_fail_message_is_refused(): void
    {
        $this->expectException(DemoStepFailed::class);
        $this->expectExceptionMessage('The limit is used up.');

        $this->client()->post('demo.probe.fail', []);
    }

    public function test_a_toastr_error_is_refused(): void
    {
        $this->expectException(DemoStepFailed::class);
        $this->expectExceptionMessage('Row not found');

        $this->client()->post('demo.probe.toastr', []);
    }

    public function test_status_false_is_refused(): void
    {
        $this->expectException(DemoStepFailed::class);
        $this->expectExceptionMessage('Not allowed');

        $this->client()->post('demo.probe.status', []);
    }

    public function test_an_accepted_form_goes_through(): void
    {
        $response = $this->client()->post('demo.probe.ok', []);

        $this->assertSame(302, $response->getStatusCode());
    }
}
