<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ResearchDashboardTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINTS = ['', '/data', '/export/csv', '/export/json', '/export/html'];

    public function test_all_reports_require_an_administrator(): void
    {
        foreach (self::ENDPOINTS as $path) {
            $this->getJson('/admin/research'.$path)->assertUnauthorized();
        }
        $this->actingAs(User::factory()->create());
        foreach (self::ENDPOINTS as $path) {
            $this->getJson('/admin/research'.$path)->assertForbidden();
        }
    }

    public function test_only_the_reviewed_publication_is_exported(): void
    {
        Http::preventStrayRequests();
        config(['ai.api_key' => 'private-ai-test-key']);
        foreach (['Admin', 'SuperAdmin'] as $name) {
            $user = User::factory()->create();
            $user->assignRole(Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']));
            $this->actingAs($user);
            $this->get('/admin/research')->assertOk()->assertSee('Экспорт')->assertSee('Для защиты');
            $data = $this->getJson('/admin/research/data')->assertOk()->assertJsonPath('version', 1)
                ->assertJsonCount(12, 'timings')->json();
            $this->assertArrayNotHasKey('hardware', $data);
            $this->assertArrayNotHasKey('reserveAudit', $data);
            $json = $this->get('/admin/research/export/json')->assertOk()
                ->assertDownload('library-stroll-research.json')->assertExactJson($data)->getContent();
            $html = $this->get('/admin/research/export/html')->assertOk()
                ->assertDownload('library-stroll-research.html')->getContent();
            $this->assertDoesNotMatchRegularExpression('/(?:src|href|action)=|https?:\/\/|<img\b/i', $html);
            $csv = $this->get('/admin/research/export/csv')->assertOk()
                ->assertDownload('library-stroll-research.csv')->streamedContent();
            $this->assertStringContainsString('stage4;timings;0;p95;', $csv);
            $this->assertStringContainsString($data['id'].';results;0;method;M0', $csv);
            foreach ([$csv, $json, $html] as $file) {
                foreach ([$user->email, 'private-ai-test-key', 'research-review', 'labelsHash', 'storage/', 'data:image', 'media_uuid'] as $secret) {
                    $this->assertStringNotContainsString($secret, $file);
                }
            }
            $this->get('/admin/research/export/sql')->assertNotFound();
        }
    }
}
