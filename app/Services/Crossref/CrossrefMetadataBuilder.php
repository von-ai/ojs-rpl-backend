<?php

declare(strict_types=1);

namespace App\Services\Crossref;

use App\Models\Article;
use App\Models\ArticleContributor;
use App\Models\Issue;
use App\Models\IssueArticle;
use App\Rules\OrcidId;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Menyusun XML deposit Crossref 5.3.1 (jurnal > edisi > artikel) untuk satu edisi terbit.
 * Hanya entri yang sudah memiliki artikel terbit dan DOI yang disertakan.
 */
class CrossrefMetadataBuilder
{
    public const NS = 'http://www.crossref.org/schema/5.3.1';

    private const NS_JATS = 'http://www.ncbi.nlm.nih.gov/JATS1';

    private const NS_AI = 'http://www.crossref.org/AccessIndicators.xsd';

    private const NS_XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    private const DOI_PATTERN = '~^10\.\d{4,9}/[-._;()/:A-Za-z0-9]+$~';

    private const LICENSES = [
        'CC BY 4.0' => 'https://creativecommons.org/licenses/by/4.0/',
        'CC BY-SA 4.0' => 'https://creativecommons.org/licenses/by-sa/4.0/',
        'CC BY-NC 4.0' => 'https://creativecommons.org/licenses/by-nc/4.0/',
        'CC BY-NC-SA 4.0' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
        'CC BY-ND 4.0' => 'https://creativecommons.org/licenses/by-nd/4.0/',
        'CC BY-NC-ND 4.0' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/',
    ];

    private DOMDocument $doc;

    /**
     * @param  array{depositor_name: string, depositor_email: string, registrant: string}  $depositor
     *
     * @throws InvalidArgumentException bila tidak ada entri yang layak didepositkan atau DOI tidak sah.
     */
    public function build(Issue $issue, string $batchId, CarbonInterface $timestamp, array $depositor): string
    {
        $issue->loadMissing('journal');
        $entries = $issue->issueArticles()->whereNotNull('doi')->whereNotNull('article_id')
            ->with(['article.contributors', 'article.journal'])->get()
            ->filter(fn (IssueArticle $entry) => $entry->article?->status === 'published');
        if ($entries->isEmpty()) {
            throw new InvalidArgumentException('Edisi tidak memiliki artikel terbit ber-DOI untuk didepositkan.');
        }
        foreach ($entries as $entry) {
            if (! preg_match(self::DOI_PATTERN, (string) $entry->doi)) {
                throw new InvalidArgumentException("DOI \"{$entry->doi}\" tidak memenuhi format Crossref (10.NNNN/sufiks).");
            }
        }

        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = true;
        $root = $this->doc->createElementNS(self::NS, 'doi_batch');
        $root->setAttribute('version', '5.3.1');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::NS_XSI);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:jats', self::NS_JATS);
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:ai', self::NS_AI);
        $root->setAttributeNS(self::NS_XSI, 'xsi:schemaLocation', self::NS.' https://www.crossref.org/schemas/crossref5.3.1.xsd');
        $this->doc->appendChild($root);

        $this->head($root, $batchId, $timestamp, $depositor);
        $journal = $this->el($this->el($root, 'body'), 'journal');
        $this->journalMetadata($journal, $issue);
        $this->journalIssue($journal, $issue);
        foreach ($entries as $entry) {
            $this->article($journal, $issue, $entry, $entry->article);
        }

        return (string) $this->doc->saveXML();
    }

    /**
     * @param  array{depositor_name: string, depositor_email: string, registrant: string}  $depositor
     */
    private function head(DOMElement $root, string $batchId, CarbonInterface $timestamp, array $depositor): void
    {
        $head = $this->el($root, 'head');
        $this->el($head, 'doi_batch_id', $batchId);
        $this->el($head, 'timestamp', $timestamp->utc()->format('YmdHisv'));
        $depositorEl = $this->el($head, 'depositor');
        $this->el($depositorEl, 'depositor_name', $depositor['depositor_name']);
        $this->el($depositorEl, 'email_address', $depositor['depositor_email']);
        $this->el($head, 'registrant', $depositor['registrant']);
    }

    private function journalMetadata(DOMElement $journal, Issue $issue): void
    {
        $meta = $this->el($journal, 'journal_metadata');
        $this->el($meta, 'full_title', $issue->journal->name);
        if (filled($issue->journal->initials)) {
            $this->el($meta, 'abbrev_title', $issue->journal->initials);
        }
        foreach (['print' => $issue->journal->issn, 'electronic' => $issue->journal->eissn] as $type => $issn) {
            if (is_string($issn) && preg_match('/^\d{4}-\d{3}[\dX]$/', $issn)) {
                $this->el($meta, 'issn', $issn)->setAttribute('media_type', $type);
            }
        }
    }

    private function journalIssue(DOMElement $journal, Issue $issue): void
    {
        $el = $this->el($journal, 'journal_issue');
        $this->date($el, $issue->publication_date ?? $issue->published_at, $issue->year);
        $this->el($this->el($el, 'journal_volume'), 'volume', (string) $issue->volume);
        $this->el($el, 'issue', (string) $issue->number);
    }

    private function article(DOMElement $journal, Issue $issue, IssueArticle $entry, Article $article): void
    {
        $el = $this->el($journal, 'journal_article');
        $el->setAttribute('publication_type', 'full_text');

        $this->el($this->el($el, 'titles'), 'title', $article->title);
        $this->contributors($el, $article);

        if (filled($article->abstract)) {
            $abstract = $this->doc->createElementNS(self::NS_JATS, 'jats:abstract');
            $abstract->appendChild($this->doc->createElementNS(self::NS_JATS, 'jats:p'))
                ->appendChild($this->doc->createTextNode($this->clean($article->abstract)));
            $el->appendChild($abstract);
        }

        $this->date($el, $article->published_at, $issue->year);
        $this->pages($el, $entry->pages);

        $license = self::LICENSES[trim((string) $article->license)] ?? null;
        if ($license) {
            $program = $this->doc->createElementNS(self::NS_AI, 'ai:program');
            $program->setAttribute('name', 'AccessIndicators');
            $program->appendChild($this->doc->createElementNS(self::NS_AI, 'ai:license_ref'))
                ->appendChild($this->doc->createTextNode($license));
            $el->appendChild($program);
        }

        $doiData = $this->el($el, 'doi_data');
        $this->el($doiData, 'doi', (string) $entry->doi);
        $this->el($doiData, 'resource', route('journal.articles.show', $article->slug));
    }

    private function contributors(DOMElement $article, Article $model): void
    {
        $people = $model->contributors;
        if ($people->isEmpty()) {
            return;
        }

        $container = $this->el($article, 'contributors');
        foreach ($people->values() as $index => $person) {
            /** @var ArticleContributor $person */
            $name = $this->el($container, 'person_name');
            $name->setAttribute('sequence', $index === 0 ? 'first' : 'additional');
            $name->setAttribute('contributor_role', 'author');

            // Crossref mewajibkan surname; nama tunggal ditaruh sebagai surname.
            $surname = filled($person->family_name) ? $person->family_name : $person->given_name;
            if (filled($person->family_name)) {
                $this->el($name, 'given_name', $person->given_name);
            }
            $this->el($name, 'surname', $surname);
            if (filled($person->affiliation)) {
                $this->el($this->el($this->el($name, 'affiliations'), 'institution'), 'institution_name', $person->affiliation);
            }
            if (is_string($person->orcid) && OrcidId::isValid($person->orcid)) {
                $this->el($name, 'ORCID', "https://orcid.org/{$person->orcid}");
            }
        }
    }

    private function date(DOMElement $parent, ?CarbonInterface $date, int $fallbackYear): void
    {
        $el = $this->el($parent, 'publication_date');
        $el->setAttribute('media_type', 'online');
        if ($date) {
            $this->el($el, 'month', $date->format('m'));
            $this->el($el, 'day', $date->format('d'));
            $this->el($el, 'year', $date->format('Y'));

            return;
        }
        $this->el($el, 'year', (string) $fallbackYear);
    }

    private function pages(DOMElement $parent, ?string $pages): void
    {
        $pages = trim((string) $pages);
        if ($pages === '') {
            return;
        }
        $container = $this->el($parent, 'pages');
        if (preg_match('/^(\w+)\s*[-\x{2010}-\x{2015}]\s*(\w+)$/u', $pages, $match)) {
            $this->el($container, 'first_page', $match[1]);
            $this->el($container, 'last_page', $match[2]);

            return;
        }
        $this->el($container, 'first_page', $pages);
    }

    private function el(DOMElement $parent, string $name, ?string $text = null): DOMElement
    {
        $element = $this->doc->createElementNS(self::NS, $name);
        $parent->appendChild($element);
        if ($text !== null) {
            $element->appendChild($this->doc->createTextNode($this->clean($text)));
        }

        return $element;
    }

    /** Buang karakter yang tidak sah pada XML 1.0. */
    private function clean(string $value): string
    {
        return trim((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value));
    }
}
