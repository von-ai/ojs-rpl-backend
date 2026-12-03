<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Article;
use App\Models\ArticleContributor;
use App\Models\Issue;
use App\Models\IssueArticle;
use App\Models\Journal;
use App\Models\Section;
use App\Models\Submission;
use App\Models\User;

/**
 * Fixture minimal edisi terbit dengan artikel ber-DOI untuk pengujian integrasi metadata.
 */
trait CreatesPublishedIssue
{
    protected Journal $journal;

    protected Section $section;

    protected Issue $issue;

    protected User $author;

    protected function createIssue(): void
    {
        $this->author = User::factory()->create();
        $this->journal = Journal::create([
            'slug' => 'sirida-makassar', 'name' => 'Jurnal Penelitian & Inovasi Daerah SIRIDA', 'initials' => 'SIRIDA',
            'issn' => '2985-7821', 'eissn' => '2985-783X', 'status' => 'active', 'version' => 1,
        ]);
        $this->section = Section::create([
            'journal_id' => $this->journal->id, 'slug' => 'inovasi', 'name' => 'Inovasi',
            'accepting_submissions' => true, 'position' => 1, 'version' => 1,
        ]);
        $this->issue = Issue::create([
            'journal_id' => $this->journal->id, 'volume' => '4', 'number' => '1', 'year' => 2026,
            'status' => 'published', 'publication_date' => '2026-11-10', 'published_at' => '2026-11-10 08:00:00',
            'doi_prefix' => '10.55981/sirida.2026.v4i1', 'version' => 1,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $contributors
     */
    protected function addArticle(string $title, string $slug, ?string $doi, string $status = 'published', ?string $pages = '1–15', array $contributors = [], string $license = 'CC BY 4.0'): Article
    {
        $submission = Submission::create([
            'journal_id' => $this->journal->id, 'section_id' => $this->section->id, 'author_id' => $this->author->id,
            'submission_number' => 'SUB-'.strtoupper(substr(md5($slug), 0, 8)), 'title' => $title,
            'abstract' => "Abstrak {$title}", 'keywords' => ['Makassar'], 'status' => 'published', 'version' => 1,
        ]);
        $article = Article::create([
            'submission_id' => $submission->id, 'journal_id' => $this->journal->id, 'section_id' => $this->section->id,
            'slug' => $slug, 'title' => $title, 'abstract' => "Abstrak {$title}", 'keywords' => ['Makassar'],
            'license' => $license, 'status' => $status, 'published_at' => '2026-11-10 08:00:00', 'version' => 1,
        ]);
        IssueArticle::create([
            'issue_id' => $this->issue->id, 'submission_id' => $submission->id, 'article_id' => $article->id,
            'position' => IssueArticle::where('issue_id', $this->issue->id)->count() + 1, 'pages' => $pages, 'doi' => $doi,
        ]);
        foreach ($contributors ?: [['given_name' => 'Andi', 'family_name' => 'Ilyas', 'affiliation' => 'BRIDA', 'orcid' => null]] as $position => $contributor) {
            ArticleContributor::create($contributor + ['article_id' => $article->id, 'position' => $position + 1]);
        }

        return $article;
    }
}
