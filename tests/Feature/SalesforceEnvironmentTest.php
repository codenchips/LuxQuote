<?php

namespace Tests\Feature;

use App\Filament\Pages\Tools;
use App\Http\Controllers\DocumentPackController;
use App\Http\Controllers\ProjectPdfController;
use App\Jobs\GeneratePdf;
use App\Models\PdfGeneration;
use App\Models\Project;
use App\Models\User;
use App\Services\DocumentPackPdfService;
use App\Services\PdfDownloadUrlService;
use App\Services\SalesforceEnvironment;
use App\Services\SalesforceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class SalesforceEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.salesforce.url' => 'https://live.example.com',
            'services.salesforce.client_id' => 'live-id',
            'services.salesforce.client_secret' => 'live-secret',
            'services.salesforce.sandbox.url' => 'https://sandbox.example.com',
            'services.salesforce.sandbox.client_id' => 'sandbox-id',
            'services.salesforce.sandbox.client_secret' => 'sandbox-secret',
            'services.salesforce.sandbox.auth_method' => 'client_credentials',
        ]);
    }

    public function test_admin_can_switch_between_live_and_sandbox(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Tools::class)
            ->assertSet('salesforceEnvironment', 'live')
            ->call('toggleSalesforceEnvironment')
            ->assertSet('salesforceEnvironment', 'sandbox')
            ->call('toggleSalesforceEnvironment')
            ->assertSet('salesforceEnvironment', 'live');
    }

    public function test_unconfigured_sandbox_cannot_be_selected(): void
    {
        config(['services.salesforce.sandbox.client_secret' => null]);
        $this->actingAs(User::factory()->admin()->create());

        Livewire::test(Tools::class)->call('toggleSalesforceEnvironment')->assertSet('salesforceEnvironment', 'live');
        $this->assertSame('live', app(SalesforceEnvironment::class)->current());
    }

    public function test_non_admin_cannot_access_or_switch_the_environment(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $page = Livewire::test(Tools::class);
        $this->actingAs(User::factory()->manager()->create());

        Livewire::test(Tools::class)->assertForbidden();
        $page->call('toggleSalesforceEnvironment')->assertForbidden();
        $this->assertSame('live', app(SalesforceEnvironment::class)->current());
    }

    public function test_sandbox_uses_its_own_credentials_and_does_not_fall_back_to_live_calendar(): void
    {
        config(['services.salesforce.sandbox.visits_calendar_id' => null]);
        app(SalesforceEnvironment::class)->set('sandbox');
        $this->assertNull(app(SalesforceEnvironment::class)->get('visits_calendar_id'));
        Http::fake(fn (Request $request) => str_contains($request->url(), '/services/oauth2/token')
            ? Http::response(['access_token' => 'sandbox-token', 'instance_url' => 'https://sandbox.example.com'])
            : Http::response(['records' => []]));

        app(SalesforceService::class)->searchOpportunities('test');

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://sandbox.example.com/')
            && str_contains($request->url(), '/services/oauth2/token')
            && $request['client_id'] === 'sandbox-id');
    }

    public function test_pdf_queued_in_another_environment_fails_safely(): void
    {
        $user = User::factory()->admin()->create();
        $project = Project::factory()->for($user)->create();
        $generation = PdfGeneration::factory()->for($user)->for($project)->create();
        $job = new GeneratePdf($generation->id);
        app(SalesforceEnvironment::class)->set('sandbox');

        $job->handle(
            app(ProjectPdfController::class),
            app(DocumentPackController::class),
            app(DocumentPackPdfService::class),
            app(PdfDownloadUrlService::class),
        );

        $this->assertSame(PdfGeneration::StatusFailed, $generation->fresh()->status);
        $this->assertStringContainsString('environment changed', $generation->fresh()->error_message);
    }
}
