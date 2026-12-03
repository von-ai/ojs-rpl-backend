<?php

declare(strict_types=1);

namespace App\Services\Oai;

use App\Models\Article;
use App\Models\Journal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use Illuminate\Database\Eloquent\Builder;

/**
 * Penyedia data OAI-PMH 2.0 untuk artikel terbit SIRIDA (NF Interoperabilitas).
 *
 * Hanya artikel berstatus `published` pada jurnal aktif yang diekspos, sama
 * dengan kriteria portal publik. Satu jurnal dipetakan menjadi satu set.
 */
class OaiPmhService
{
    public const NS_OAI = 'http://www.openarchives.org/OAI/2.0/';

    public const NS_OAI_DC = 'http://www.openarchives.org/OAI/2.0/oai_dc/';

    public const NS_DC = 'http://purl.org/dc/elements/1.1/';

    public const NS_OAI_ID = 'http://www.openarchives.org/OAI/2.0/oai-identifier';

    private const NS_XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    private const GRANULARITY = 'YYYY-MM-DDThh:mm:ssZ';

    private const METADATA_PREFIX = 'oai_dc';

    /** Argumen yang diizinkan per verb: [wajib, opsional]. */
    private const VERBS = [
        'Identify' => [[], []],
        'ListMetadataFormats' => [[], ['identifier']],
        'ListSets' => [[], ['resumptionToken']],
        'ListIdentifiers' => [['metadataPrefix'], ['from', 'until', 'set', 'resumptionToken']],
        'ListRecords' => [['metadataPrefix'], ['from', 'until', 'set', 'resumptionToken']],
        'GetRecord' => [['identifier', 'metadataPrefix'], []],
    ];

    /**
     * @param  array<string, mixed>  $params  Parameter GET/POST apa adanya.
     */
    public function handle(array $params, string $baseUrl): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->createElementNS(self::NS_OAI, 'OAI-PMH');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::NS_XSI);
        $root->setAttributeNS(self::NS_XSI, 'xsi:schemaLocation', self::NS_OAI.' http://www.openarchives.org/OAI/2.0/OAI-PMH.xsd');
        $doc->appendChild($root);
        $this->text($doc, $root, 'responseDate', CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z'));

        $request = $this->text($doc, $root, 'request', $baseUrl);

        try {
            $verb = $this->validate($params);
            foreach ($params as $name => $value) {
                $request->setAttribute((string) $name, $this->clean((string) $value));
            }
            match ($verb) {
                'Identify' => $this->identify($doc, $root, $baseUrl),
                'ListMetadataFormats' => $this->listMetadataFormats($doc, $root, $params),
                'ListSets' => $this->listSets($doc, $root, $params),
                'ListIdentifiers' => $this->listRecords($doc, $root, $params, headersOnly: true),
                'ListRecords' => $this->listRecords($doc, $root, $params, headersOnly: false),
                'GetRecord' => $this->getRecord($doc, $root, $params),
            };
        } catch (OaiException $e) {
            // Spesifikasi §3.6: pada badVerb/badArgument elemen request tidak memuat atribut.
            if (in_array($e->oaiCode, ['badVerb', 'badArgument'], true)) {
                foreach (iterator_to_array($request->attributes) as $attribute) {
                    $request->removeAttributeNode($attribute);
                }
            }
            $this->removeChildrenExcept($root, ['responseDate', 'request']);
            $error = $this->text($doc, $root, 'error', $e->getMessage());
            $error->setAttribute('code', $e->oaiCode);
        }

        return (string) $doc->saveXML();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function validate(array $params): string
    {
        $verb = $params['verb'] ?? null;
        if (! is_string($verb) || ! isset(self::VERBS[$verb])) {
            throw new OaiException('badVerb', 'Verb tidak dikenal atau tidak diberikan.');
        }

        [$required, $optional] = self::VERBS[$verb];
        $args = array_diff_key($params, ['verb' => true]);
        foreach ($args as $name => $value) {
            if (! is_string($value)) {
                throw new OaiException('badArgument', "Argumen {$name} tidak boleh diulang atau berupa larik.");
            }
            if (! in_array($name, [...$required, ...$optional], true)) {
                throw new OaiException('badArgument', "Argumen {$name} tidak valid untuk verb {$verb}.");
            }
        }

        // resumptionToken bersifat eksklusif: tidak boleh digabung argumen lain.
        if (isset($args['resumptionToken'])) {
            if (count($args) > 1) {
                throw new OaiException('badArgument', 'resumptionToken bersifat eksklusif dan tidak boleh digabung dengan argumen lain.');
            }

            return $verb;
        }

        foreach ($required as $name) {
            if (! isset($args[$name]) || $args[$name] === '') {
                throw new OaiException('badArgument', "Argumen {$name} wajib diisi.");
            }
        }

        return $verb;
    }

    private function identify(DOMDocument $doc, DOMElement $root, string $baseUrl): void
    {
        $identify = $this->child($doc, $root, 'Identify');
        $this->text($doc, $identify, 'repositoryName', (string) config('oai.repository_name'));
        $this->text($doc, $identify, 'baseURL', $baseUrl);
        $this->text($doc, $identify, 'protocolVersion', '2.0');
        $this->text($doc, $identify, 'adminEmail', (string) config('oai.admin_email'));
        $earliest = $this->publishedArticles()->min('updated_at');
        $this->text($doc, $identify, 'earliestDatestamp', $earliest
            ? CarbonImmutable::parse($earliest, 'UTC')->format('Y-m-d\TH:i:s\Z')
            : '1970-01-01T00:00:00Z');
        $this->text($doc, $identify, 'deletedRecord', 'no');
        $this->text($doc, $identify, 'granularity', self::GRANULARITY);

        $description = $this->child($doc, $identify, 'description');
        $oaiId = $doc->createElementNS(self::NS_OAI_ID, 'oai-identifier');
        $oaiId->setAttributeNS(self::NS_XSI, 'xsi:schemaLocation', self::NS_OAI_ID.' http://www.openarchives.org/OAI/2.0/oai-identifier.xsd');
        $description->appendChild($oaiId);
        foreach ([
            'scheme' => 'oai',
            'repositoryIdentifier' => $this->repositoryIdentifier(),
            'delimiter' => ':',
            'sampleIdentifier' => $this->identifierFor('01ARZ3NDEKTSV4RRFFQ69G5FAV'),
        ] as $name => $value) {
            $oaiId->appendChild($doc->createElementNS(self::NS_OAI_ID, $name, $this->clean($value)));
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function listMetadataFormats(DOMDocument $doc, DOMElement $root, array $params): void
    {
        if (isset($params['identifier'])) {
            $this->findArticle((string) $params['identifier']);
        }

        $formats = $this->child($doc, $root, 'ListMetadataFormats');
        $format = $this->child($doc, $formats, 'metadataFormat');
        $this->text($doc, $format, 'metadataPrefix', self::METADATA_PREFIX);
        $this->text($doc, $format, 'schema', 'http://www.openarchives.org/OAI/2.0/oai_dc.xsd');
        $this->text($doc, $format, 'metadataNamespace', self::NS_OAI_DC);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function listSets(DOMDocument $doc, DOMElement $root, array $params): void
    {
        // Daftar set selalu dikirim utuh dalam satu halaman, jadi token apa pun tidak pernah sah.
        if (isset($params['resumptionToken'])) {
            throw new OaiException('badResumptionToken', 'ListSets tidak menggunakan resumptionToken.');
        }

        $journals = Journal::query()->where('status', 'active')->orderBy('slug')->get(['slug', 'name']);
        if ($journals->isEmpty()) {
            throw new OaiException('noSetHierarchy', 'Repositori belum memiliki set.');
        }

        $list = $this->child($doc, $root, 'ListSets');
        foreach ($journals as $journal) {
            $set = $this->child($doc, $list, 'set');
            $this->text($doc, $set, 'setSpec', $journal->slug);
            $this->text($doc, $set, 'setName', $journal->name);
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function listRecords(DOMDocument $doc, DOMElement $root, array $params, bool $headersOnly): void
    {
        $verb = $headersOnly ? 'ListIdentifiers' : 'ListRecords';
        $criteria = isset($params['resumptionToken'])
            ? $this->decodeToken((string) $params['resumptionToken'], $verb)
            : $this->criteriaFrom($params);

        $pageSize = max(1, (int) config('oai.page_size'));
        $query = $this->filtered($criteria);
        $total = (clone $query)->count();
        if ($total === 0) {
            throw new OaiException('noRecordsMatch', 'Tidak ada rekaman yang cocok dengan kombinasi argumen tersebut.');
        }
        if ($criteria['offset'] >= $total) {
            throw new OaiException('badResumptionToken', 'resumptionToken sudah tidak berlaku.');
        }

        $articles = $query->with(['journal', 'contributors', 'galleys', 'issueEntries.issue'])
            ->orderBy('updated_at')->orderBy('id')
            ->offset($criteria['offset'])->limit($pageSize)->get();

        $list = $this->child($doc, $root, $verb);
        foreach ($articles as $article) {
            if ($headersOnly) {
                $this->header($doc, $list, $article);

                continue;
            }
            $record = $this->child($doc, $list, 'record');
            $this->header($doc, $record, $article);
            $this->metadata($doc, $record, $article);
        }

        $next = $criteria['offset'] + $articles->count();
        $token = $this->text($doc, $list, 'resumptionToken', $next < $total
            ? $this->encodeToken([...$criteria, 'offset' => $next, 'verb' => $verb])
            : '');
        $token->setAttribute('completeListSize', (string) $total);
        $token->setAttribute('cursor', (string) $criteria['offset']);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function getRecord(DOMDocument $doc, DOMElement $root, array $params): void
    {
        $article = $this->findArticle((string) $params['identifier']);
        if ($params['metadataPrefix'] !== self::METADATA_PREFIX) {
            throw new OaiException('cannotDisseminateFormat', 'Format metadata tidak didukung; gunakan oai_dc.');
        }

        $article->load(['journal', 'contributors', 'galleys', 'issueEntries.issue']);
        $get = $this->child($doc, $root, 'GetRecord');
        $record = $this->child($doc, $get, 'record');
        $this->header($doc, $record, $article);
        $this->metadata($doc, $record, $article);
    }

    private function header(DOMDocument $doc, DOMElement $parent, Article $article): void
    {
        $header = $this->child($doc, $parent, 'header');
        $this->text($doc, $header, 'identifier', $this->identifierFor($article->id));
        $this->text($doc, $header, 'datestamp', $this->datestamp($article->updated_at));
        $this->text($doc, $header, 'setSpec', (string) $article->journal?->slug);
    }

    private function metadata(DOMDocument $doc, DOMElement $record, Article $article): void
    {
        $metadata = $this->child($doc, $record, 'metadata');
        $dc = $doc->createElementNS(self::NS_OAI_DC, 'oai_dc:dc');
        $dc->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:dc', self::NS_DC);
        $dc->setAttributeNS(self::NS_XSI, 'xsi:schemaLocation', self::NS_OAI_DC.' http://www.openarchives.org/OAI/2.0/oai_dc.xsd');
        $metadata->appendChild($dc);

        $entry = $article->issueEntries->first();
        $issue = $entry?->issue;
        $journal = $article->journal;

        $elements = [['title', $article->title]];
        foreach ($article->contributors as $contributor) {
            $elements[] = ['creator', trim($contributor->family_name
                ? "{$contributor->family_name}, {$contributor->given_name}"
                : $contributor->given_name)];
        }
        foreach ((array) $article->keywords as $keyword) {
            $elements[] = ['subject', (string) $keyword];
        }
        $elements[] = ['description', $article->abstract];
        $elements[] = ['publisher', $journal?->publisher ?: $journal?->name];
        $elements[] = ['date', $article->published_at?->utc()->format('Y-m-d')];
        $elements[] = ['type', 'Text'];
        $elements[] = ['type', 'info:eu-repo/semantics/article'];
        if ($article->galleys->contains(fn ($galley) => strtolower((string) $galley->format) === 'pdf')) {
            $elements[] = ['format', 'application/pdf'];
        }
        $elements[] = ['identifier', route('journal.articles.show', $article->slug)];
        if ($entry?->doi) {
            $elements[] = ['identifier', "https://doi.org/{$entry->doi}"];
        }
        $source = collect([$journal?->name, $journal?->issn ? "ISSN {$journal->issn}" : null])->filter()->implode('; ');
        if ($issue) {
            $source .= ($source !== '' ? '; ' : '')."Vol. {$issue->volume} No. {$issue->number} ({$issue->year})";
        }
        $elements[] = ['source', $source];
        $elements[] = ['rights', $article->license];

        foreach ($elements as [$name, $value]) {
            $value = $this->clean((string) $value);
            if ($value !== '') {
                $dc->appendChild($doc->createElementNS(self::NS_DC, "dc:{$name}"))->appendChild($doc->createTextNode($value));
            }
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{from: ?string, until: ?string, set: ?string, prefix: string, offset: int}
     */
    private function criteriaFrom(array $params): array
    {
        if ($params['metadataPrefix'] !== self::METADATA_PREFIX) {
            throw new OaiException('cannotDisseminateFormat', 'Format metadata tidak didukung; gunakan oai_dc.');
        }

        $from = isset($params['from']) ? $this->parseDate((string) $params['from'], false) : null;
        $until = isset($params['until']) ? $this->parseDate((string) $params['until'], true) : null;
        if ($from && $until) {
            if (strlen((string) $params['from']) !== strlen((string) $params['until'])) {
                throw new OaiException('badArgument', 'Granularitas from dan until harus sama.');
            }
            if ($from->greaterThan($until)) {
                throw new OaiException('badArgument', 'Nilai from tidak boleh lebih besar dari until.');
            }
        }

        return [
            'from' => $from?->format('Y-m-d H:i:s'),
            'until' => $until?->format('Y-m-d H:i:s'),
            'set' => isset($params['set']) ? (string) $params['set'] : null,
            'prefix' => self::METADATA_PREFIX,
            'offset' => 0,
        ];
    }

    private function parseDate(string $value, bool $endOfPeriod): CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC');
            $valid = $date !== false && $date->format('Y-m-d') === $value;

            return $valid ? ($endOfPeriod ? $date->endOfDay() : $date) : throw new OaiException('badArgument', "Format tanggal {$value} tidak valid.");
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value)) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, 'UTC');
            if ($date !== false && $date->format('Y-m-d\TH:i:s\Z') === $value) {
                return $date;
            }
        }

        throw new OaiException('badArgument', "Format tanggal {$value} tidak valid; gunakan YYYY-MM-DD atau YYYY-MM-DDThh:mm:ssZ.");
    }

    /**
     * @param  array{from: ?string, until: ?string, set: ?string, prefix: string, offset: int}  $criteria
     * @return Builder<Article>
     */
    private function filtered(array $criteria): Builder
    {
        return $this->publishedArticles()
            ->when($criteria['from'], fn (Builder $q, string $from) => $q->where('updated_at', '>=', $from))
            ->when($criteria['until'], fn (Builder $q, string $until) => $q->where('updated_at', '<=', $until))
            ->when($criteria['set'], fn (Builder $q, string $set) => $q->whereHas('journal', fn (Builder $j) => $j->where('slug', $set)));
    }

    /**
     * @return Builder<Article>
     */
    private function publishedArticles(): Builder
    {
        return Article::query()->where('status', 'published')
            ->whereHas('journal', fn (Builder $q) => $q->where('status', 'active'));
    }

    private function findArticle(string $identifier): Article
    {
        $prefix = 'oai:'.$this->repositoryIdentifier().':';
        $id = str_starts_with($identifier, $prefix) ? substr($identifier, strlen($prefix)) : '';
        $article = preg_match('/^[0-9A-Za-z]{26}$/', $id) ? $this->publishedArticles()->whereKey($id)->first() : null;

        return $article ?? throw new OaiException('idDoesNotExist', 'Identifier tidak ditemukan pada repositori ini.');
    }

    private function identifierFor(string $articleId): string
    {
        return 'oai:'.$this->repositoryIdentifier().':'.$articleId;
    }

    private function repositoryIdentifier(): string
    {
        return (string) config('oai.repository_identifier');
    }

    private function datestamp(?CarbonInterface $date): string
    {
        return ($date ? CarbonImmutable::instance($date) : CarbonImmutable::createFromTimestampUTC(0))
            ->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Token tanpa status di server: kriteria pencarian + offset, ditandatangani HMAC.
     *
     * @param  array<string, mixed>  $payload
     */
    private function encodeToken(array $payload): string
    {
        $body = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');

        return $body.'.'.hash_hmac('sha256', $body, (string) config('app.key'));
    }

    /**
     * @return array{from: ?string, until: ?string, set: ?string, prefix: string, offset: int}
     */
    private function decodeToken(string $token, string $verb): array
    {
        [$body, $signature] = array_pad(explode('.', $token, 2), 2, '');
        $payload = hash_equals(hash_hmac('sha256', $body, (string) config('app.key')), $signature)
            ? json_decode((string) base64_decode(strtr($body, '-_', '+/')), true)
            : null;

        if (! is_array($payload) || ($payload['verb'] ?? null) !== $verb || ! is_int($payload['offset'] ?? null) || $payload['offset'] < 0) {
            throw new OaiException('badResumptionToken', 'resumptionToken tidak valid atau milik verb lain.');
        }

        return [
            'from' => $payload['from'] ?? null,
            'until' => $payload['until'] ?? null,
            'set' => $payload['set'] ?? null,
            'prefix' => self::METADATA_PREFIX,
            'offset' => $payload['offset'],
        ];
    }

    private function child(DOMDocument $doc, DOMElement $parent, string $name): DOMElement
    {
        $element = $doc->createElementNS(self::NS_OAI, $name);
        $parent->appendChild($element);

        return $element;
    }

    private function text(DOMDocument $doc, DOMElement $parent, string $name, string $value): DOMElement
    {
        $element = $this->child($doc, $parent, $name);
        $element->appendChild($doc->createTextNode($this->clean($value)));

        return $element;
    }

    /** Buang karakter yang tidak sah pada XML 1.0 agar dokumen tetap well-formed. */
    private function clean(string $value): string
    {
        return trim((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value));
    }

    /**
     * @param  list<string>  $keep
     */
    private function removeChildrenExcept(DOMElement $root, array $keep): void
    {
        foreach (iterator_to_array($root->childNodes) as $node) {
            if (! ($node instanceof DOMElement) || ! in_array($node->localName, $keep, true)) {
                $root->removeChild($node);
            }
        }
    }
}
