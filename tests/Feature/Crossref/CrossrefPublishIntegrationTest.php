<?php

declare(strict_types=1);

namespace Tests\Feature\Crossref;

use App\Models\Issue;
use App\Models\IssueArticle;
use App\Models\User;
use Database\Seeders\JournalManagerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CrossrefPublishIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Issue $issue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(JournalManagerSeeder::class);
        $this->actingAs(User::where('email', 'yusuf.brida@makassar.go.id')->firstOrFail());

        $this->issue = Issue::findOrFail('ISSUE-01JARK960A');
        foreach ($this->issue->issueArticles as $index => $entry) {
            $this->preparePublication($entry->submission);
            $entry->update(['doi' => '10.55981/sirida.2026.v6i2.0'.($index + 1)]);
        }
    }

    private function enableCrossref(): void
    {
        config([
            'services.crossref.enabled' => true, 'services.crossref.login_id' => 'brida/sirida',
            'services.crossref.login_password' => 'sandi-uji', 'services.crossref.depositor_email' => 'jurnal@brida.test',
        ]);
    }

    private function messages(): array
    {
        return DB::table('outbox_messages')->where('type', 'crossref.deposit')->get()->all();
    }

    public function test_menerbitkan_edisi_mencatat_pesan_deposit_crossref_di_outbox(): void
    {
        $this->enableCrossref();
        $this->assertGreaterThan(0, IssueArticle::where('issue_id', $this->issue->id)->count());

        $this->post('/journalmanager/issues/ISSUE-01JARK960A/publish')
            ->assertRedirect('/journalmanager/issues/ISSUE-01JARK960A')
            ->assertSessionHas('status');

        $this->assertSame('published', $this->issue->fresh()->status);
        $messages = $this->messages();
        $this->assertCount(1, $messages);
        $this->assertSame('pending', $messages[0]->status);
        $this->assertSame(['issue_id' => 'ISSUE-01JARK960A'], json_decode($messages[0]->payload, true));
    }

    public function test_menerbitkan_edisi_tanpa_crossref_tidak_membuat_pesan(): void
    {
        config(['services.crossref.enabled' => false]);

        $this->post('/journalmanager/issues/ISSUE-01JARK960A/publish')->assertSessionHas('status');

        $this->assertSame('published', $this->issue->fresh()->status);
        $this->assertSame([], $this->messages());
    }
}
