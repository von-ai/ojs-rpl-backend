<?php

declare(strict_types=1);

namespace Tests\Feature\Crossref;

use App\Services\Crossref\CrossrefMetadataBuilder;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\CreatesPublishedIssue;
use Tests\TestCase;

class CrossrefMetadataBuilderTest extends TestCase
{
    use CreatesPublishedIssue, RefreshDatabase;

    private const DEPOSITOR = ['depositor_name' => 'BRIDA Kota Makassar', 'depositor_email' => 'jurnal@brida.test', 'registrant' => 'BRIDA Kota Makassar'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->createIssue();
    }

    private function build(): string
    {
        return app(CrossrefMetadataBuilder::class)->build(
            $this->issue->fresh(), 'sirida-batch-1', CarbonImmutable::parse('2026-12-03 10:15:30.123', 'UTC'), self::DEPOSITOR,
        );
    }

    private function dom(string $xml): DOMDocument
    {
        $doc = new DOMDocument;
        $this->assertTrue($doc->loadXML($xml));

        return $doc;
    }

    private function assertValidCrossref(DOMDocument $doc): void
    {
        libxml_use_internal_errors(true);
        $valid = $doc->schemaValidate(base_path('tests/Fixtures/crossref/crossref5.3.1.xsd'));
        $errors = collect(libxml_get_errors())->map(fn ($e) => trim($e->message))->implode("\n");
        libxml_clear_errors();
        $this->assertTrue($valid, "XML tidak valid terhadap skema Crossref 5.3.1:\n{$errors}");
    }

    private function xp(DOMDocument $doc): DOMXPath
    {
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('c', CrossrefMetadataBuilder::NS);
        $xp->registerNamespace('jats', 'http://www.ncbi.nlm.nih.gov/JATS1');
        $xp->registerNamespace('ai', 'http://www.crossref.org/AccessIndicators.xsd');

        return $xp;
    }

    public function test_xml_valid_terhadap_skema_crossref_5_3_1(): void
    {
        $this->addArticle('Evaluasi Lorong Wisata', 'evaluasi-lorong', '10.55981/sirida.2026.v4i1.01', contributors: [
            ['given_name' => 'Andi', 'family_name' => 'Ilyas', 'affiliation' => 'BRIDA Kota Makassar', 'orcid' => '0000-0002-1825-0097'],
            ['given_name' => 'Siti', 'family_name' => 'Aminah', 'affiliation' => 'Universitas Hasanuddin', 'orcid' => null],
        ]);
        $this->addArticle('Tata Kelola Data Terbuka', 'tata-kelola', '10.55981/sirida.2026.v4i1.02', pages: '16');

        $doc = $this->dom($this->build());

        $this->assertValidCrossref($doc);
    }

    public function test_kepala_batch_dan_metadata_jurnal(): void
    {
        $this->addArticle('Evaluasi Lorong Wisata', 'evaluasi-lorong', '10.55981/sirida.2026.v4i1.01');
        $xp = $this->xp($this->dom($this->build()));

        $this->assertSame('sirida-batch-1', $xp->evaluate('string(//c:head/c:doi_batch_id)'));
        $this->assertSame('20261203101530123', $xp->evaluate('string(//c:head/c:timestamp)'));
        $this->assertSame('jurnal@brida.test', $xp->evaluate('string(//c:depositor/c:email_address)'));
        $this->assertSame('BRIDA Kota Makassar', $xp->evaluate('string(//c:head/c:registrant)'));
        $this->assertSame('Jurnal Penelitian & Inovasi Daerah SIRIDA', $xp->evaluate('string(//c:journal_metadata/c:full_title)'));
        $this->assertSame('SIRIDA', $xp->evaluate('string(//c:journal_metadata/c:abbrev_title)'));
        $this->assertSame('2985-7821', $xp->evaluate('string(//c:issn[@media_type="print"])'));
        $this->assertSame('2985-783X', $xp->evaluate('string(//c:issn[@media_type="electronic"])'));
        $this->assertSame('4', $xp->evaluate('string(//c:journal_issue/c:journal_volume/c:volume)'));
        $this->assertSame('1', $xp->evaluate('string(//c:journal_issue/c:issue)'));
        $this->assertSame('2026', $xp->evaluate('string(//c:journal_issue/c:publication_date/c:year)'));
    }

    public function test_metadata_artikel_doi_url_landing_orcid_lisensi_dan_halaman(): void
    {
        $this->addArticle('Evaluasi Lorong Wisata', 'evaluasi-lorong', '10.55981/sirida.2026.v4i1.01', contributors: [
            ['given_name' => 'Andi', 'family_name' => 'Ilyas', 'affiliation' => 'BRIDA Kota Makassar', 'orcid' => '0000-0002-1825-0097'],
            ['given_name' => 'Siti', 'family_name' => 'Aminah', 'affiliation' => '', 'orcid' => null],
        ]);
        $xp = $this->xp($this->dom($this->build()));

        $this->assertSame('10.55981/sirida.2026.v4i1.01', $xp->evaluate('string(//c:journal_article/c:doi_data/c:doi)'));
        $this->assertSame(route('journal.articles.show', 'evaluasi-lorong'), $xp->evaluate('string(//c:journal_article/c:doi_data/c:resource)'));
        $this->assertSame('Abstrak Evaluasi Lorong Wisata', $xp->evaluate('string(//jats:abstract/jats:p)'));
        $this->assertSame('https://creativecommons.org/licenses/by/4.0/', $xp->evaluate('string(//ai:license_ref)'));
        $this->assertSame('1', $xp->evaluate('string(//c:pages/c:first_page)'));
        $this->assertSame('15', $xp->evaluate('string(//c:pages/c:last_page)'));
        $this->assertSame('2026-11-10', sprintf('%s-%s-%s', $xp->evaluate('string(//c:journal_article/c:publication_date/c:year)'), $xp->evaluate('string(//c:journal_article/c:publication_date/c:month)'), $xp->evaluate('string(//c:journal_article/c:publication_date/c:day)')));

        $this->assertSame('first', $xp->evaluate('string(//c:person_name[1]/@sequence)'));
        $this->assertSame('additional', $xp->evaluate('string(//c:person_name[2]/@sequence)'));
        $this->assertSame('https://orcid.org/0000-0002-1825-0097', $xp->evaluate('string(//c:person_name[1]/c:ORCID)'));
        $this->assertSame(0, $xp->query('//c:person_name[2]/c:ORCID')->length);
        $this->assertSame(0, $xp->query('//c:person_name[2]/c:affiliations')->length);
    }

    public function test_kontributor_bernama_tunggal_dan_orcid_tidak_valid(): void
    {
        $this->addArticle('Naskah Nama Tunggal', 'nama-tunggal', '10.55981/sirida.2026.v4i1.03', contributors: [
            ['given_name' => 'Suharto', 'family_name' => null, 'affiliation' => 'BRIDA', 'orcid' => '0000-0002-1825-0098'],
        ]);
        $doc = $this->dom($this->build());
        $xp = $this->xp($doc);

        $this->assertValidCrossref($doc);
        $this->assertSame('Suharto', $xp->evaluate('string(//c:person_name/c:surname)'));
        $this->assertSame(0, $xp->query('//c:person_name/c:given_name')->length);
        $this->assertSame(0, $xp->query('//c:person_name/c:ORCID')->length, 'ORCID dengan checksum salah tidak boleh dikirim ke Crossref.');
    }

    public function test_lisensi_tidak_dikenal_dan_halaman_kosong_dilewati_tetap_valid(): void
    {
        $this->addArticle('Naskah Lisensi Khusus', 'lisensi-khusus', '10.55981/sirida.2026.v4i1.04', pages: null, license: 'Lisensi Internal');
        $doc = $this->dom($this->build());
        $xp = $this->xp($doc);

        $this->assertValidCrossref($doc);
        $this->assertSame(0, $xp->query('//ai:program')->length);
        $this->assertSame(0, $xp->query('//c:pages')->length);
    }

    public function test_hanya_artikel_terbit_ber_doi_yang_disertakan(): void
    {
        $this->addArticle('Terbit', 'terbit', '10.55981/sirida.2026.v4i1.01');
        $this->addArticle('Tanpa DOI', 'tanpa-doi', null);
        $this->addArticle('Masih In Press', 'in-press', '10.55981/sirida.2026.v4i1.09', status: 'in_press');
        $xp = $this->xp($this->dom($this->build()));

        $this->assertSame(['10.55981/sirida.2026.v4i1.01'], collect($xp->query('//c:journal_article/c:doi_data/c:doi'))->map->textContent->all());
    }

    public function test_karakter_khusus_di_escape_dan_karakter_ilegal_dibuang(): void
    {
        $this->addArticle("Studi <A&B> \"Kota\" \x01Cerdas", 'karakter-khusus', '10.55981/sirida.2026.v4i1.05');
        $doc = $this->dom($this->build());

        $this->assertValidCrossref($doc);
        $this->assertSame('Studi <A&B> "Kota" Cerdas', $this->xp($doc)->evaluate('string(//c:journal_article/c:titles/c:title)'));
    }

    public function test_edisi_tanpa_artikel_layak_ditolak(): void
    {
        $this->addArticle('Tanpa DOI', 'tanpa-doi', null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tidak memiliki artikel terbit ber-DOI');
        $this->build();
    }

    public function test_doi_tidak_sah_ditolak_sebelum_dikirim(): void
    {
        $this->addArticle('DOI Rusak', 'doi-rusak', '10.55981/sirida 2026!');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tidak memenuhi format Crossref');
        $this->build();
    }
}
