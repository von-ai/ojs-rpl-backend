<?php

declare(strict_types=1);

namespace Tests\Feature\Oai;

use App\Models\Article;
use App\Models\ArticleContributor;
use App\Models\FileEntry;
use App\Models\Galley;
use App\Models\Issue;
use App\Models\Journal;
use App\Models\Section;
use App\Models\Submission;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OaiPmhTest extends TestCase
{
    use RefreshDatabase;

    private Journal $journal;

    private Section $section;

    private Issue $issue;

    private User $author;

    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();

        config(['oai.repository_identifier' => 'sirida.test', 'oai.page_size' => 100]);

        $this->author = User::factory()->create();
        $this->journal = Journal::create([
            'slug' => 'sirida-makassar', 'name' => 'Jurnal SIRIDA', 'issn' => '2985-7821',
            'publisher' => 'BRIDA Kota Makassar', 'status' => 'active', 'version' => 1,
        ]);
        $this->section = Section::create([
            'journal_id' => $this->journal->id, 'slug' => 'inovasi', 'name' => 'Inovasi',
            'accepting_submissions' => true, 'position' => 1, 'version' => 1,
        ]);
        $this->issue = Issue::create([
            'journal_id' => $this->journal->id, 'volume' => '4', 'number' => '1', 'year' => 2026,
            'status' => 'published', 'publication_date' => now(), 'version' => 1,
        ]);
        $this->article = $this->publishedArticle('Evaluasi Lorong Wisata & Smart City', 'evaluasi-lorong', '2026-11-10 08:00:00');
    }

    private function publishedArticle(string $title, string $slug, string $updatedAt, string $status = 'published', ?Journal $journal = null): Article
    {
        $journal ??= $this->journal;
        $section = $journal->is($this->journal) ? $this->section : Section::create([
            'journal_id' => $journal->id, 'slug' => 'bagian-'.$slug, 'name' => 'Bagian',
            'accepting_submissions' => true, 'position' => 1, 'version' => 1,
        ]);
        $submission = Submission::create([
            'journal_id' => $journal->id, 'section_id' => $section->id, 'author_id' => $this->author->id,
            'submission_number' => 'SUB-'.strtoupper(substr(md5($slug), 0, 8)), 'title' => $title,
            'abstract' => 'Abstrak <b>uji</b> untuk '.$title, 'keywords' => ['Smart City', 'Makassar'],
            'status' => 'published', 'version' => 1,
        ]);
        $article = Article::create([
            'submission_id' => $submission->id, 'journal_id' => $journal->id, 'section_id' => $section->id,
            'slug' => $slug, 'title' => $title, 'abstract' => 'Abstrak <b>uji</b> untuk '.$title,
            'keywords' => ['Smart City', 'Makassar'], 'license' => 'CC BY 4.0', 'status' => $status,
            'published_at' => $updatedAt, 'version' => 1,
        ]);
        Article::whereKey($article->id)->toBase()->update(['updated_at' => $updatedAt]);
        $this->issue->articles()->attach($article->id, ['position' => 1, 'pages' => '1-15', 'doi' => '10.55981/sirida.2026.v4i1.'.substr(md5($slug), 0, 4)]);
        ArticleContributor::create([
            'article_id' => $article->id, 'given_name' => 'Andi', 'family_name' => 'Ilyas',
            'affiliation' => 'BRIDA', 'orcid' => '0000-0002-1825-0097', 'position' => 1,
        ]);
        $file = FileEntry::create([
            'storage_disk' => 'azure', 'storage_path' => "g/{$slug}.pdf", 'original_name' => 'a.pdf',
            'mime_type' => 'application/pdf', 'byte_size' => 1, 'checksum_sha256' => hash('sha256', $slug),
            'virus_scan_status' => 'clean', 'created_by' => $this->author->id,
        ]);
        $galley = Galley::create([
            'submission_id' => $submission->id, 'file_id' => $file->id, 'format' => 'pdf', 'stage' => 'approved',
            'status' => 'active', 'checksum_sha256' => $file->checksum_sha256, 'label' => 'PDF', 'version' => 1,
        ]);
        $article->galleys()->attach($galley->id, ['position' => 1]);

        return $article->fresh();
    }

    /** @param  array<string, string>  $query */
    private function oai(array $query): DOMDocument
    {
        $response = $this->get('/oai?'.http_build_query($query));
        $response->assertOk();
        $this->assertStringStartsWith('text/xml', (string) $response->headers->get('Content-Type'));

        return $this->parse($response->getContent());
    }

    private function parse(string $xml): DOMDocument
    {
        $doc = new DOMDocument;
        $this->assertTrue($doc->loadXML($xml), 'Respons OAI-PMH harus well-formed XML.');

        return $doc;
    }

    private function assertValidOai(DOMDocument $doc): void
    {
        libxml_use_internal_errors(true);
        $valid = $doc->schemaValidate(base_path('tests/Fixtures/oai/oai-validation.xsd'));
        $errors = collect(libxml_get_errors())->map(fn ($e) => trim($e->message))->implode("\n");
        libxml_clear_errors();
        $this->assertTrue($valid, "Respons tidak valid terhadap skema OAI-PMH 2.0:\n{$errors}");
    }

    private function xpath(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('o', 'http://www.openarchives.org/OAI/2.0/');
        $xp->registerNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        $xp->registerNamespace('oai_dc', 'http://www.openarchives.org/OAI/2.0/oai_dc/');

        return $xp;
    }

    private function errorCode(DOMDocument $doc): ?string
    {
        $node = $this->xpath($doc)->query('/o:OAI-PMH/o:error')->item(0);

        return $node?->getAttribute('code');
    }

    public function test_identify_valid_terhadap_skema_oai_pmh(): void
    {
        $doc = $this->oai(['verb' => 'Identify']);

        $this->assertValidOai($doc);
        $xp = $this->xpath($doc);
        $this->assertSame('2.0', $xp->evaluate('string(//o:Identify/o:protocolVersion)'));
        $this->assertSame(route('oai'), $xp->evaluate('string(//o:Identify/o:baseURL)'));
        $this->assertSame('2026-11-10T08:00:00Z', $xp->evaluate('string(//o:Identify/o:earliestDatestamp)'));
        $this->assertSame('no', $xp->evaluate('string(//o:Identify/o:deletedRecord)'));
        $this->assertSame('YYYY-MM-DDThh:mm:ssZ', $xp->evaluate('string(//o:Identify/o:granularity)'));
        $this->assertStringContainsString('oai:sirida.test:', $xp->evaluate('string(//o:Identify//*[local-name()="sampleIdentifier"])'));
    }

    public function test_list_metadata_formats_hanya_oai_dc(): void
    {
        $doc = $this->oai(['verb' => 'ListMetadataFormats']);

        $this->assertValidOai($doc);
        $this->assertSame('oai_dc', $this->xpath($doc)->evaluate('string(//o:metadataPrefix)'));

        $this->assertValidOai($this->oai(['verb' => 'ListMetadataFormats', 'identifier' => "oai:sirida.test:{$this->article->id}"]));
        $this->assertSame('idDoesNotExist', $this->errorCode($this->oai(['verb' => 'ListMetadataFormats', 'identifier' => 'oai:sirida.test:tidak-ada'])));
    }

    public function test_list_sets_memetakan_jurnal_aktif(): void
    {
        Journal::create(['slug' => 'jurnal-nonaktif', 'name' => 'Nonaktif', 'status' => 'inactive', 'version' => 1]);
        $doc = $this->oai(['verb' => 'ListSets']);

        $this->assertValidOai($doc);
        $this->assertSame(['sirida-makassar'], collect($this->xpath($doc)->query('//o:set/o:setSpec'))->map->textContent->all());
    }

    public function test_get_record_menampilkan_dublin_core_lengkap(): void
    {
        $doc = $this->oai(['verb' => 'GetRecord', 'metadataPrefix' => 'oai_dc', 'identifier' => "oai:sirida.test:{$this->article->id}"]);

        $this->assertValidOai($doc);
        $xp = $this->xpath($doc);
        $this->assertSame('Evaluasi Lorong Wisata & Smart City', $xp->evaluate('string(//dc:title)'));
        $this->assertSame('Ilyas, Andi', $xp->evaluate('string(//dc:creator)'));
        $this->assertSame(['Smart City', 'Makassar'], collect($xp->query('//dc:subject'))->map->textContent->all());
        $this->assertSame('BRIDA Kota Makassar', $xp->evaluate('string(//dc:publisher)'));
        $this->assertSame('2026-11-10', $xp->evaluate('string(//dc:date)'));
        $this->assertSame('application/pdf', $xp->evaluate('string(//dc:format)'));
        $this->assertSame('CC BY 4.0', $xp->evaluate('string(//dc:rights)'));
        $this->assertStringContainsString('Vol. 4 No. 1 (2026)', $xp->evaluate('string(//dc:source)'));
        $identifiers = collect($xp->query('//dc:identifier'))->map->textContent->all();
        $this->assertContains(route('journal.articles.show', 'evaluasi-lorong'), $identifiers);
        $this->assertTrue(collect($identifiers)->contains(fn ($i) => str_starts_with($i, 'https://doi.org/10.55981/sirida.2026.v4i1.')));
        $this->assertSame('sirida-makassar', $xp->evaluate('string(//o:header/o:setSpec)'));
    }

    public function test_get_record_menolak_identifier_dan_format_tidak_valid(): void
    {
        $this->assertSame('idDoesNotExist', $this->errorCode($this->oai(['verb' => 'GetRecord', 'metadataPrefix' => 'oai_dc', 'identifier' => 'oai:sirida.test:01ARZ3NDEKTSV4RRFFQ69G5FAV'])));
        $this->assertSame('idDoesNotExist', $this->errorCode($this->oai(['verb' => 'GetRecord', 'metadataPrefix' => 'oai_dc', 'identifier' => "oai:lain.test:{$this->article->id}"])));
        $this->assertSame('cannotDisseminateFormat', $this->errorCode($this->oai(['verb' => 'GetRecord', 'metadataPrefix' => 'marcxml', 'identifier' => "oai:sirida.test:{$this->article->id}"])));
        $this->assertSame('badArgument', $this->errorCode($this->oai(['verb' => 'GetRecord', 'metadataPrefix' => 'oai_dc'])));
    }

    public function test_hanya_artikel_terbit_pada_jurnal_aktif_yang_dipanen(): void
    {
        $this->publishedArticle('Artikel Dalam Proses', 'dalam-proses', '2026-11-11 08:00:00', 'in_press');
        $this->publishedArticle('Artikel Ditarik', 'ditarik', '2026-11-11 08:00:00', 'retracted');
        $hidden = Journal::create(['slug' => 'jurnal-nonaktif', 'name' => 'Nonaktif', 'status' => 'inactive', 'version' => 1]);
        $this->publishedArticle('Artikel Jurnal Nonaktif', 'jurnal-nonaktif-artikel', '2026-11-11 08:00:00', 'published', $hidden);

        $doc = $this->oai(['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']);

        $this->assertValidOai($doc);
        $this->assertCount(1, $this->xpath($doc)->query('//o:record'));
        $this->assertStringNotContainsString('Dalam Proses', $doc->saveXML());
        $this->assertStringNotContainsString('Ditarik', $doc->saveXML());
        $this->assertStringNotContainsString('Nonaktif', $doc->saveXML());
    }

    public function test_list_identifiers_hanya_memuat_header(): void
    {
        $doc = $this->oai(['verb' => 'ListIdentifiers', 'metadataPrefix' => 'oai_dc', 'set' => 'sirida-makassar']);

        $this->assertValidOai($doc);
        $xp = $this->xpath($doc);
        $this->assertCount(1, $xp->query('//o:ListIdentifiers/o:header'));
        $this->assertCount(0, $xp->query('//o:metadata'));
    }

    public function test_filter_tanggal_dan_set(): void
    {
        $base = ['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc'];

        $this->assertValidOai($this->oai($base + ['from' => '2026-11-10', 'until' => '2026-11-10']));
        $this->assertValidOai($this->oai($base + ['from' => '2026-11-10T08:00:00Z', 'until' => '2026-11-10T08:00:00Z']));
        $this->assertSame('noRecordsMatch', $this->errorCode($this->oai($base + ['until' => '2026-11-09'])));
        $this->assertSame('noRecordsMatch', $this->errorCode($this->oai($base + ['from' => '2026-11-11'])));
        $this->assertSame('noRecordsMatch', $this->errorCode($this->oai($base + ['set' => 'jurnal-lain'])));
        $this->assertSame('badArgument', $this->errorCode($this->oai($base + ['from' => '2026-11-12', 'until' => '2026-11-10'])));
        $this->assertSame('badArgument', $this->errorCode($this->oai($base + ['from' => '2026-11-10', 'until' => '2026-11-10T08:00:00Z'])));
        $this->assertSame('badArgument', $this->errorCode($this->oai($base + ['from' => '10-11-2026'])));
        $this->assertSame('badArgument', $this->errorCode($this->oai($base + ['from' => '2026-02-31'])));
        $this->assertSame('cannotDisseminateFormat', $this->errorCode($this->oai(['verb' => 'ListRecords', 'metadataPrefix' => 'mods'])));
    }

    public function test_resumption_token_membagi_daftar_menjadi_halaman(): void
    {
        config(['oai.page_size' => 1]);
        $second = $this->publishedArticle('Artikel Kedua', 'kedua', '2026-11-12 08:00:00');

        $first = $this->oai(['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']);
        $this->assertValidOai($first);
        $xp = $this->xpath($first);
        $token = $xp->evaluate('string(//o:resumptionToken)');
        $this->assertNotSame('', $token);
        $this->assertSame('2', $xp->evaluate('string(//o:resumptionToken/@completeListSize)'));
        $this->assertSame('0', $xp->evaluate('string(//o:resumptionToken/@cursor)'));
        $this->assertSame("oai:sirida.test:{$this->article->id}", $xp->evaluate('string(//o:record/o:header/o:identifier)'));

        $last = $this->oai(['verb' => 'ListRecords', 'resumptionToken' => $token]);
        $this->assertValidOai($last);
        $xp = $this->xpath($last);
        $this->assertSame("oai:sirida.test:{$second->id}", $xp->evaluate('string(//o:record/o:header/o:identifier)'));
        $this->assertSame('', $xp->evaluate('string(//o:resumptionToken)'));
        $this->assertSame('1', $xp->evaluate('string(//o:resumptionToken/@cursor)'));
    }

    public function test_resumption_token_dipalsukan_atau_milik_verb_lain_ditolak(): void
    {
        config(['oai.page_size' => 1]);
        $this->publishedArticle('Artikel Kedua', 'kedua', '2026-11-12 08:00:00');
        $token = $this->xpath($this->oai(['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']))->evaluate('string(//o:resumptionToken)');

        $this->assertSame('badResumptionToken', $this->errorCode($this->oai(['verb' => 'ListRecords', 'resumptionToken' => $token.'x'])));
        $this->assertSame('badResumptionToken', $this->errorCode($this->oai(['verb' => 'ListRecords', 'resumptionToken' => 'sampah'])));
        $this->assertSame('badResumptionToken', $this->errorCode($this->oai(['verb' => 'ListIdentifiers', 'resumptionToken' => $token])));
        $this->assertSame('badResumptionToken', $this->errorCode($this->oai(['verb' => 'ListSets', 'resumptionToken' => $token])));
        $this->assertSame('badArgument', $this->errorCode($this->oai(['verb' => 'ListRecords', 'resumptionToken' => $token, 'set' => 'x'])));
    }

    public function test_verb_dan_argumen_tidak_valid(): void
    {
        $bad = $this->oai(['verb' => 'Hapus']);
        $this->assertSame('badVerb', $this->errorCode($bad));
        $this->assertValidOai($bad);
        $this->assertSame('badVerb', $this->errorCode($this->oai([])));

        $extra = $this->oai(['verb' => 'Identify', 'foo' => 'bar']);
        $this->assertSame('badArgument', $this->errorCode($extra));
        $this->assertValidOai($extra);
        // §3.6: pada badArgument elemen request tidak memuat atribut.
        $this->assertSame(0, $this->xpath($extra)->query('/o:OAI-PMH/o:request/@*')->length);

        $this->assertSame('badArgument', $this->errorCode($this->oai(['verb' => 'ListSets', 'metadataPrefix' => 'oai_dc'])));
        $this->assertSame('badArgument', $this->errorCode($this->oai(['verb' => 'ListRecords'])));
    }

    public function test_argumen_berulang_ditolak(): void
    {
        // §3.6: verb yang berulang termasuk badVerb; argumen lain yang berulang adalah badArgument.
        $response = $this->get('/oai?verb=Identify&verb=ListSets');
        $this->assertSame('badVerb', $this->errorCode($this->parse($response->getContent())));

        $response = $this->get('/oai?verb=ListRecords&metadataPrefix=oai_dc&metadataPrefix=oai_dc');
        $this->assertSame('badArgument', $this->errorCode($this->parse($response->getContent())));

        $response = $this->get('/oai?verb=ListRecords&metadataPrefix=oai_dc&set[]=a&set[]=b');
        $this->assertSame('badArgument', $this->errorCode($this->parse($response->getContent())));
    }

    public function test_request_memuat_atribut_argumen_pada_respons_sukses(): void
    {
        $doc = $this->oai(['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc']);
        $request = $this->xpath($doc)->query('/o:OAI-PMH/o:request')->item(0);

        $this->assertSame('ListRecords', $request->getAttribute('verb'));
        $this->assertSame('oai_dc', $request->getAttribute('metadataPrefix'));
        $this->assertSame(route('oai'), $request->textContent);
    }

    public function test_post_form_encoded_didukung_tanpa_token_csrf(): void
    {
        $response = $this->post('/oai', ['verb' => 'Identify']);

        $response->assertOk();
        $this->assertValidOai($this->parse($response->getContent()));
    }

    public function test_repositori_kosong(): void
    {
        Article::query()->update(['status' => 'retracted']);

        $this->assertSame('noRecordsMatch', $this->errorCode($this->oai(['verb' => 'ListRecords', 'metadataPrefix' => 'oai_dc'])));
        $identify = $this->oai(['verb' => 'Identify']);
        $this->assertValidOai($identify);
        $this->assertSame('1970-01-01T00:00:00Z', $this->xpath($identify)->evaluate('string(//o:earliestDatestamp)'));
    }
}
