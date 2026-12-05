<?php

namespace Maqiis\DocumentBuilder\Tests\Pdf;

use Fagus\Fagus;
use Maqiis\DocumentBuilder\Media\ImageResolver;
use Maqiis\DocumentBuilder\Pdf\FagusEngine;
use Maqiis\DocumentBuilder\Media\ImageSourcePolicy;
use Maqiis\DocumentBuilder\Qr\QrCodeGenerator;
use Maqiis\DocumentBuilder\Render\HtmlRenderer;
use Maqiis\DocumentBuilder\Render\RenderContext;
use Maqiis\DocumentBuilder\Render\RenderedDocument;
use Maqiis\DocumentBuilder\Sanitize\HtmlSanitizer;
use Maqiis\DocumentBuilder\Schema\SchemaValidator;
use Maqiis\DocumentBuilder\Variable\ArrayVariableResolver;
use Maqiis\DocumentBuilder\Variable\VariableSyntax;
use PHPUnit\Framework\TestCase;

/**
 * Geometri halaman Fagus disusun dengan CSS cetak, bukan paginator: test tanpa binary memeriksa
 * CSS dan HTML yang dikirim; test dengan binary merender sungguhan. Kesetaraan dengan cetak
 * browser diperiksa manual terhadap fixture (lihat README, bagian Fagus).
 */
class FagusEngineTest extends TestCase
{
    private const MEASURED = ['header' => 28.0, 'footer' => 6.0, 'watermarkPt' => 90.0, 'anchors' => []];

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, list<array<string, mixed>>>  $blocks  blok pengganti per zona
     */
    private function document(string $fixture, array $overrides = [], array $blocks = []): RenderedDocument
    {
        $raw = array_replace_recursive(json_decode((string) file_get_contents(dirname(__DIR__).'/fixtures/'.$fixture), true), $overrides);

        foreach ($blocks as $zone => $list) {
            $raw['zones'][$zone]['blocks'] = $list;
        }

        $template = SchemaValidator::validate($raw);

        $context = new RenderContext(
            $template->style,
            $template->page,
            new HtmlSanitizer,
            new VariableSyntax(new ArrayVariableResolver(['student' => ['name' => 'Fatimah']])),
            ImageSourcePolicy::permissive(),
            new class implements QrCodeGenerator
            {
                public function toSvg(string $payload, float $sizeMm): string
                {
                    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect width="1" height="1"/></svg>';
                }
            },
        );

        return (new HtmlRenderer)->render($template, $context);
    }

    private function fixedQr(string $id, float $top, float $left): array
    {
        return ['id' => $id, 'type' => 'qrcode', 'props' => ['payload' => 'x', 'sizeMm' => 20, 'positionMode' => 'fixed', 'topMm' => $top, 'leftMm' => $left]];
    }

    private function requireFagus(): void
    {
        if (! class_exists(Fagus::class)) {
            $this->markTestSkipped('nforst/fagus tidak terpasang.');
        }
    }

    public function test_engine_reports_its_name(): void
    {
        $this->assertSame('fagus', (new FagusEngine)->name());
    }

    public function test_zones_widen_the_page_margin_only_on_the_pages_where_they_show(): void
    {
        // Kop first-only dan kaki all, keduanya "auto": margin = margin halaman + tinggi terukur.
        $html = (new FagusEngine)->html($this->document('surat-tabel-panjang.json'), self::MEASURED);

        preg_match('/@page\{size:210mm 297mm;margin:20mm.*?\}\}/', $html, $other);
        preg_match('/@page :first\{.*?\}\}/', $html, $first);

        $this->assertStringContainsString('margin:20mm 20mm 26mm 25mm;', $other[0]);
        $this->assertStringContainsString('@top-center{content:none;', $other[0]);
        $this->assertStringContainsString('@bottom-center{content:element(dbFooter);', $other[0]);
        $this->assertStringContainsString('margin:48mm 20mm 26mm 25mm;', $first[0]);
        $this->assertStringContainsString('@top-center{content:element(dbHeader);', $first[0]);
        $this->assertStringContainsString('@bottom-center{content:element(dbFooter);', $first[0]);
        // Aturan @page milik builder (margin 0) tidak boleh menang.
        $this->assertGreaterThan(strrpos($html, '@page{size:210mm 297mm;margin:0}'), strpos($html, '@page{size:210mm 297mm;margin:20mm'));
    }

    public function test_a_fixed_height_zone_keeps_its_space_where_its_content_is_hidden(): void
    {
        // Paginator memberi zona bertinggi tetap kotak setinggi itu di setiap halaman.
        $html = (new FagusEngine)->html($this->document('surat-tabel-panjang.json', [
            'zones' => ['header' => ['repeat' => 'except-first', 'height' => 15]],
        ]), self::MEASURED);

        $this->assertStringContainsString('@page :first{margin:35mm 20mm 26mm 25mm;', $html);
        $this->assertStringContainsString('@page{size:210mm 297mm;margin:35mm 20mm 26mm 25mm;', $html);
        $this->assertStringContainsString('style="height:15mm;overflow:hidden"', $html);
    }

    public function test_page_number_markers_become_css_counters(): void
    {
        $html = (new FagusEngine)->html($this->document('surat-tabel-panjang.json'), self::MEASURED);

        $this->assertStringContainsString('<span class="db-fagus-page"></span>', $html);
        $this->assertStringContainsString('<span class="db-fagus-pages"></span>', $html);
        $this->assertStringContainsString('.db-fagus-pages::after{content:counter(pages)}', $html);
        $this->assertStringNotContainsString(VariableSyntax::PAGE_MARKER_CLASS.'"', $html);
    }

    public function test_watermark_is_centred_on_the_paper_from_the_top_left_corner_box(): void
    {
        $html = (new FagusEngine)->html($this->document('surat-satu-halaman.json', ['watermark' => ['text' => 'DRAF', 'opacity' => 0.2]]), self::MEASURED);

        $this->assertStringContainsString('@top-left-corner{content:element(dbWatermark);', $html);
        $this->assertStringContainsString('left:105mm;top:148.5mm;', $html);
        $this->assertStringContainsString('font-size:90pt', $html);
        $this->assertStringContainsString('style="opacity:0.2">DRAF</div>', $html);
    }

    public function test_a_fixed_qr_in_a_zone_is_placed_from_the_paper_edge_outside_the_zone_clip(): void
    {
        $html = (new FagusEngine)->html($this->document('surat-tabel-panjang.json', ['zones' => ['header' => ['height' => 15]]], ['header' => [
            ['id' => 'p', 'type' => 'paragraph', 'props' => ['text' => 'Kop']],
            $this->fixedQr('q', 5, 10),
        ]]), self::MEASURED);

        // Bingkai kop berada di margin atas (20mm) dan margin kiri (25mm) kertas.
        $this->assertMatchesRegularExpression(
            '#<div style="height:15mm;overflow:hidden">.*?</div><div style="position:absolute;left:-15mm;top:-15mm"><svg#s',
            $html,
        );
    }

    public function test_a_fixed_qr_in_the_body_moves_to_the_corner_box_of_the_page_its_block_lands_on(): void
    {
        $document = $this->document('surat-tabel-panjang.json', [], ['body' => [
            $this->fixedQr('q1', 10, 170),
            ['id' => 'p', 'type' => 'paragraph', 'props' => ['text' => 'Isi']],
            $this->fixedQr('q2', 250, 20),
        ]]);

        $html = (new FagusEngine)->html($document, ['anchors' => [
            'db-fagus-qr-b-0' => [1, 25.0, 20.0],
            'db-fagus-qr-b-1' => [3, 25.0, 140.0],
        ]] + self::MEASURED);

        // Titik asal pojok kanan atas: lebar kertas 210mm dikurangi margin kanan 20mm.
        $this->assertStringContainsString('<div class="db-fagus-fixed"><div style="position:absolute;left:-20mm;top:10mm"><svg', $html);
        $this->assertStringContainsString('<div class="db-fagus-fixed"><div style="position:absolute;left:-170mm;top:250mm"><svg', $html);
        $this->assertSame(4, substr_count($html, 'class="db-fagus-fixed"'));
        $this->assertStringNotContainsString('db-qrcode__wrap--fixed', $html);
    }

    public function test_renders_a_multi_page_letter_with_the_same_page_count_as_the_browser(): void
    {
        $this->requireFagus();

        $engine = new FagusEngine;
        $pdf = $engine->render($this->document('surat-tabel-panjang.json'));

        $this->assertStringStartsWith('%PDF-', $pdf);
        // Sama dengan paginator browser dan mpdf untuk fixture ini (verify-print).
        $this->assertSame(3, $engine->lastPageCount());
    }

    public function test_embeds_the_package_fonts_instead_of_system_fonts(): void
    {
        $this->requireFagus();

        $pdf = (new FagusEngine)->render($this->document('surat-satu-halaman.json', ['style' => ['fontFamily' => 'almarai']]));

        $this->assertStringContainsString('+Almarai-Regular', $this->inflated($pdf));
    }

    /** Fagus memampatkan objek PDF (termasuk nama font) ke object stream. */
    private function inflated(string $pdf): string
    {
        preg_match_all('#stream\r?\n(.*?)\r?\nendstream#s', $pdf, $streams);

        return implode("\n", array_map(static fn (string $data): string => (string) @gzuncompress($data), $streams[1]));
    }

    public function test_images_are_read_only_through_the_image_resolver(): void
    {
        $this->requireFagus();

        $file = tempnam(sys_get_temp_dir(), 'db-fagus-');
        $image = imagecreatetruecolor(4, 4);
        imagepng($image, $file);

        $resolver = new class($file) implements ImageResolver
        {
            /** @var list<string> */
            public array $asked = [];

            public function __construct(private readonly string $file) {}

            public function resolve(string $src): string
            {
                $this->asked[] = $src;

                return $src === 'https://sekolah.test/storage/kop.png' ? $this->file : $src;
            }
        };

        $document = $this->document('surat-satu-halaman.json', [], ['body' => [
            ['id' => 'a', 'type' => 'image', 'props' => ['src' => 'https://sekolah.test/storage/kop.png']],
            ['id' => 'b', 'type' => 'image', 'props' => ['src' => 'https://luar.test/gambar.png']],
        ]]);

        try {
            $pdf = (new FagusEngine(images: $resolver))->render($document);
        } finally {
            @unlink($file);
        }

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(['https://sekolah.test/storage/kop.png', 'https://luar.test/gambar.png'], $resolver->asked);
        $this->assertSame(1, preg_match_all('#/Subtype\s*/Image#', $pdf));
    }

    public function test_reports_a_missing_package_as_an_unavailable_engine(): void
    {
        if (class_exists(Fagus::class)) {
            $this->markTestSkipped('nforst/fagus terpasang.');
        }

        $this->expectExceptionMessage('Engine PDF "fagus" tidak tersedia');

        (new FagusEngine)->render($this->document('surat-satu-halaman.json'));
    }
}
