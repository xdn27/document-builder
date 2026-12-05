<?php

namespace Maqiis\DocumentBuilder\Pdf;

use Fagus\Document;
use Fagus\Engine;
use Fagus\Fagus;
use Fagus\Layout;
use Fagus\Layout\Element;
use Maqiis\DocumentBuilder\Asset\AssetLoader;
use Maqiis\DocumentBuilder\Media\ImageResolver;
use Maqiis\DocumentBuilder\Render\RenderedDocument;
use Maqiis\DocumentBuilder\Schema\ZoneRepeat;
use Maqiis\DocumentBuilder\Support\Mm;
use Maqiis\DocumentBuilder\Variable\VariableSyntax;
use Throwable;

/**
 * Merender lewat Fagus (nforst/fagus): mesin tata letak bergaya Chrome yang berjalan sebagai
 * proses pekerja lokal — tanpa browser, tanpa layanan terpisah, tanpa akses jaringan.
 *
 * Fagus tidak menjalankan skrip, jadi paginator builder tidak ikut. Halaman disusun dengan CSS
 * cetak yang dipahami Fagus, dengan geometri yang sama dengan kotak halaman paginator:
 *
 * - @page memberi ukuran kertas dan margin; kop dan kaki menambah margin atas/bawah setinggi
 *   zonanya, lalu tampil sebagai elemen berjalan (position: running) di margin box tepat di atas
 *   dan di bawah badan. @page :first menangani zona first-only dan except-first.
 * - {{ page }} dan {{ pages }} menjadi counter(page) dan counter(pages).
 * - Zona "auto" dan ukuran watermark diukur dalam satu render probe (reportLayout), sebagaimana
 *   paginator mengukurnya lewat DOM. QR berposisi tetap butuh satu render tambahan untuk
 *   mengetahui halaman dan letak bloknya.
 *
 * Gambar: data URI dibaca Fagus langsung. URL lain hanya dijawab bila ImageResolver
 * memetakannya ke berkas lokal; selebihnya tidak dimuat, karena Fagus tidak mengambil apa pun
 * dari jaringan dan adapter ini juga tidak.
 */
final class FagusEngine implements PdfEngine
{
    /** Ukuran awal watermark sebelum dikecilkan, sama dengan paginator dan mpdf. */
    private const WATERMARK_MAX_PT = 120;

    private const PT_TO_MM = 25.4 / 72;

    private const FIXED_QR_PATTERN = '#<div class="db-qrcode__wrap db-qrcode__wrap--fixed"[^>]*\bdata-top="([^"]*)" data-left="([^"]*)">(.*?)</div>#s';

    private const NO_MEASUREMENTS = ['header' => null, 'footer' => null, 'watermarkPt' => null, 'anchors' => []];

    private ?Engine $engine = null;

    private ?int $lastPageCount = null;

    /**
     * @param  string|null  $binary  null = FAGUS_BINARY, lalu binary yang dipasang plugin Composer
     * @param  bool  $sandbox  false hanya untuk lingkungan yang tidak mengizinkan sandbox Linux
     */
    public function __construct(
        private readonly ?string $binary = null,
        private readonly float $timeoutSeconds = 60.0,
        private readonly bool $sandbox = true,
        private readonly ?ImageResolver $images = null,
    ) {}

    public function name(): string
    {
        return 'fagus';
    }

    /** Jumlah halaman render terakhir; null sebelum ada render. */
    public function lastPageCount(): ?int
    {
        return $this->lastPageCount;
    }

    public function render(RenderedDocument $document): string
    {
        if (! class_exists(Fagus::class)) {
            throw PdfRenderingException::engineUnavailable($this->name(), 'nforst/fagus');
        }

        try {
            $measured = $this->measure($document);
            $html = $this->html($document, $measured);

            if (preg_match(self::FIXED_QR_PATTERN, $document->bodyHtml()) === 1) {
                $measured['anchors'] = $this->anchors($this->fagus($html)->reportLayout()->render($this->engine())->layout());
                $html = $this->html($document, $measured);
            }

            $pdf = $this->fagus($html)->render($this->engine());
            $this->lastPageCount = $pdf->pages();

            return $pdf->bytes();
        } catch (Throwable $e) {
            throw PdfRenderingException::engineFailed($this->name(), $e);
        }
    }

    /**
     * HTML yang dikirim ke Fagus. Publik supaya bisa diuji tanpa binary Fagus.
     *
     * @param  array{header: ?float, footer: ?float, watermarkPt: ?float, anchors: array<string, array{int, float, float}>}  $measured
     *
     * @internal
     */
    public function html(RenderedDocument $document, array $measured = self::NO_MEASUREMENTS): string
    {
        $page = $document->pageSetup();
        $header = $this->zoneContent($document->headerHtml());
        $footer = $this->zoneContent($document->footerHtml());
        $headerHeight = $this->zoneHeight($document->headerHeight(), $header === null ? 0.0 : $measured['header']);
        $footerHeight = $this->zoneHeight($document->footerHeight(), $footer === null ? 0.0 : $measured['footer']);

        // Aturan @page milik builder (margin 0, untuk kotak halaman paginator) harus kalah, jadi
        // aturan halaman adapter ini ditaruh sesudahnya.
        $css = $document->css()
            .$this->pageCss($document, $header !== null, $footer !== null, $headerHeight, $footerHeight)
            .'.doc-flow{width:auto}'
            .'.db-fagus-zone{width:100%}'
            .'.db-fagus-header{position:running(dbHeader)}'
            .'.db-fagus-footer{position:running(dbFooter)}'
            .'.db-fagus-page::after{content:counter(page)}'
            .'.db-fagus-pages::after{content:counter(pages)}'
            .'.db-fagus-anchor{position:relative;width:0;height:0}'
            .'.db-fagus-fixed{position:running(dbFixed);width:0;height:0}'
            .$this->watermarkCss($document, $measured['watermarkPt']);

        $zones = '';

        if ($header !== null) {
            // Tinggi kop full-bleed adalah cadangan hasil hitungan, bukan tinggi yang ditetapkan
            // penyusun: zonanya tetap "auto" dan tidak boleh memotong gambar yang menembus margin.
            $zones .= $this->zoneElement('header', $header, $document->headerBleedsToTop() ? 'auto' : $document->headerHeight(), $page->margin->top, $page->margin->left);
        }

        if ($footer !== null) {
            $zones .= $this->zoneElement('footer', $footer, $document->footerHeight(), $page->heightMm() - $page->margin->bottom - $footerHeight, $page->margin->left);
        }

        return '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>Dokumen</title>'
            .'<style>'.$css.'</style></head><body><div class="doc-root">'
            .$zones
            .$this->watermarkHtml($document)
            .'<div class="doc-flow">'.$this->bodyFixedQr($this->pageNumbers($document->bodyHtml()), $document, $measured['anchors']).'</div>'
            .'</div></body></html>';
    }

    /**
     * Ukuran, margin, dan zona per halaman. Kop menempati jalur tepat di atas badan (margin box
     * atas, rata bawah) dan kaki tepat di bawahnya (margin box bawah, rata atas) — sama dengan
     * kotak halaman paginator, yang menumpuk kop, badan, dan kaki di dalam margin halaman.
     */
    private function pageCss(RenderedDocument $document, bool $header, bool $footer, float $headerHeight, float $footerHeight): string
    {
        $page = $document->pageSetup();
        $margin = $page->margin;

        // Zona bertinggi tetap memakan tempatnya di setiap halaman, juga di halaman tempat isinya
        // tidak tampil: paginator memberi kotak zona tinggi itu apa pun isinya. Zona "auto" yang
        // tidak tampil tidak memakan tempat.
        $headerFixed = is_float($document->headerHeight()) && ! $document->headerBleedsToTop();
        $footerFixed = is_float($document->footerHeight());
        $watermark = $document->watermark()->isEmpty() ? 'none' : 'element(dbWatermark)';

        $rule = function (bool $first) use ($document, $margin, $header, $footer, $headerHeight, $footerHeight, $headerFixed, $footerFixed, $watermark): string {
            $withHeader = $header && $this->appearsOn($document->headerRepeat(), $first);
            $withFooter = $footer && $this->appearsOn($document->footerRepeat(), $first);

            return sprintf(
                'margin:%s %s %s %s;'
                .'@top-left-corner{content:%s;vertical-align:top;padding:0;margin:0}'
                .'@top-right-corner{content:element(dbFixed);vertical-align:top;padding:0;margin:0}'
                .'@top-center{content:%s;vertical-align:bottom;padding:0;margin:0}'
                .'@bottom-center{content:%s;vertical-align:top;padding:0;margin:0}',
                Mm::css($margin->top + ($withHeader || $headerFixed ? $headerHeight : 0.0)),
                Mm::css($margin->right),
                Mm::css($margin->bottom + ($withFooter || $footerFixed ? $footerHeight : 0.0)),
                Mm::css($margin->left),
                $watermark,
                $withHeader ? 'element(dbHeader)' : 'none',
                $withFooter ? 'element(dbFooter)' : 'none',
            );
        };

        return sprintf(
            '@page{size:%s %s;%s}@page :first{%s}',
            Mm::css($page->widthMm()),
            Mm::css($page->heightMm()),
            $rule(false),
            $rule(true),
        );
    }

    private function appearsOn(ZoneRepeat $repeat, bool $firstPage): bool
    {
        return match ($repeat) {
            ZoneRepeat::FirstOnly => $firstPage,
            ZoneRepeat::ExceptFirst => ! $firstPage,
            default => true,
        };
    }

    private function zoneHeight(float|string $declared, ?float $measured): float
    {
        return is_string($declared) ? ($measured ?? 0.0) : $declared;
    }

    /**
     * Zona menjadi elemen berjalan. Isinya dibingkai: bingkai bertinggi tetap memotong isinya seperti
     * paginator, sedangkan QR berposisi tetap diletakkan di luar potongan itu, relatif terhadap
     * bingkai. Letak bingkai di kertas sudah pasti — kop tepat di margin atas halaman, kaki tepat di
     * atas margin bawah — jadi posisi QR dari tepi kertas cukup dikurangi titik asal itu.
     */
    private function zoneElement(string $name, string $html, float|string $declared, float $originTopMm, float $originLeftMm): string
    {
        [$flow, $fixed] = $this->pullFixedQr($html);

        $qr = '';

        foreach ($fixed as [$topMm, $leftMm, $svg]) {
            $qr .= sprintf(
                '<div style="position:absolute;left:%s;top:%s">%s</div>',
                Mm::css($leftMm - $originLeftMm),
                Mm::css($topMm - $originTopMm),
                $svg,
            );
        }

        // Sama dengan paginator: hanya zona bertinggi tetap yang dipotong.
        $clip = is_string($declared) ? '' : ' style="height:'.Mm::css($declared).';overflow:hidden"';

        return sprintf(
            '<div class="db-fagus-zone db-fagus-%s doc-zone"><div style="position:relative"><div%s>%s</div>%s</div></div>',
            $name,
            $clip,
            $flow,
            $qr,
        );
    }

    /**
     * Mengeluarkan QR berposisi tetap dari $html.
     *
     * @return array{0: string, 1: list<array{float, float, string}>} HTML tanpa QR tetap, dan [atas, kiri, svg] tiap QR
     */
    private function pullFixedQr(string $html): array
    {
        $found = [];
        $rest = preg_replace_callback(self::FIXED_QR_PATTERN, function (array $m) use (&$found): string {
            $found[] = [(float) $m[1], (float) $m[2], $m[3]];

            return '';
        }, $html);

        return [$rest ?? $html, $found];
    }

    private function zoneContent(?string $html): ?string
    {
        return $html === null || trim($html) === '' ? null : $this->pageNumbers($html);
    }

    /** Penanda nomor halaman diisi paginator di browser; di sini oleh counter CSS. */
    private function pageNumbers(string $html): string
    {
        return str_replace(
            ['<span class="'.VariableSyntax::PAGE_MARKER_CLASS.'"></span>', '<span class="'.VariableSyntax::PAGES_MARKER_CLASS.'"></span>'],
            ['<span class="db-fagus-page"></span>', '<span class="db-fagus-pages"></span>'],
            $html,
        );
    }

    /**
     * QR berposisi tetap di badan diukur dari tepi kertas halaman tempat bloknya jatuh, seperti di
     * kotak halaman paginator. Kotak absolut di area isi yang melewati tepinya membuat Fagus
     * memperkecil seluruh halaman (shrink-to-fit ala Chrome), jadi QR halaman itu dipindah ke
     * margin box pojok kanan atas — titik asalnya tetap: tepi atas kertas, lebar kertas dikurangi
     * margin kanan. Elemen berjalan kosong sesudahnya menghentikannya di halaman berikutnya.
     *
     * @param  array<string, array{int, float, float}>  $anchors  dari render pertama
     */
    private function bodyFixedQr(string $html, RenderedDocument $document, array $anchors): string
    {
        preg_match_all(self::FIXED_QR_PATTERN, $html, $matches, PREG_SET_ORDER);

        $originX = $document->pageSetup()->widthMm() - $document->pageSetup()->margin->right;
        $perPage = [];

        foreach ($matches as $index => $m) {
            $page = $anchors["db-fagus-qr-b-{$index}"][0] ?? null;

            if ($page !== null) {
                $perPage[$page][] = sprintf(
                    '<div style="position:absolute;left:%s;top:%s">%s</div>',
                    Mm::css((float) $m[2] - $originX),
                    Mm::css((float) $m[1]),
                    $m[3],
                );
            }
        }

        $index = 0;
        $placed = [];

        return (string) preg_replace_callback(self::FIXED_QR_PATTERN, function () use (&$index, &$placed, $anchors, $perPage): string {
            $id = 'db-fagus-qr-b-'.$index++;
            $page = $anchors[$id][0] ?? null;
            $art = '';

            if ($page !== null && ! isset($placed[$page])) {
                $placed[$page] = true;
                $art = '<div class="db-fagus-fixed">'.implode('', $perPage[$page]).'</div><div class="db-fagus-fixed"></div>';
            }

            return $art.'<div id="'.$id.'" class="db-fagus-anchor"></div>';
        }, $html);
    }

    /** @return array<string, array{int, float, float}> id jangkar => [halaman, x, y], x dan y dalam mm dari tepi kertas */
    private function anchors(Layout $layout): array
    {
        $anchors = [];

        foreach ($layout->elements as $element) {
            $box = $element->boxes[0] ?? null;

            if ($box !== null && str_starts_with($element->id, 'db-fagus-qr-')) {
                $anchors[$element->id] = [$box->page, $box->x * self::PT_TO_MM, $box->y * self::PT_TO_MM];
            }
        }

        return $anchors;
    }

    private function watermarkHtml(RenderedDocument $document): string
    {
        $watermark = $document->watermark();

        if ($watermark->isEmpty()) {
            return '';
        }

        return sprintf(
            '<div class="db-fagus-watermark" aria-hidden="true"><div class="db-fagus-watermark__text" style="opacity:%s">%s</div></div>',
            rtrim(rtrim(number_format($watermark->opacity, 3, '.', ''), '0'), '.'),
            htmlspecialchars($watermark->text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        );
    }

    /**
     * Watermark dipusatkan ke kertas, bukan ke area isi yang margin atasnya bisa berbeda di halaman
     * pertama. Ia menjadi elemen berjalan di margin box pojok kiri atas — kotak yang titik asalnya
     * selalu tepi kertas — lalu digeser ke tengah kertas dari sana.
     */
    private function watermarkCss(RenderedDocument $document, ?float $sizePt): string
    {
        if ($document->watermark()->isEmpty()) {
            return '';
        }

        $page = $document->pageSetup();

        return sprintf(
            '.db-fagus-watermark{position:running(dbWatermark);width:0;height:0}'
            .'.db-fagus-watermark__text{position:absolute;left:%s;top:%s;transform:translate(-50%%,-50%%) rotate(-45deg);'
            .'font-weight:bold;line-height:1;white-space:nowrap;color:#000;font-size:%spt}',
            Mm::css($page->widthMm() / 2),
            Mm::css($page->heightMm() / 2),
            rtrim(rtrim(number_format($sizePt ?? self::WATERMARK_MAX_PT, 2, '.', ''), '0'), '.'),
        );
    }

    /**
     * Satu render probe: zona "auto" selebar area isi, dan teks watermark pada 120pt.
     * Tidak dijalankan bila tidak ada yang perlu diukur.
     *
     * @return array{header: ?float, footer: ?float, watermarkPt: ?float, anchors: array<string, array{int, float, float}>}
     */
    private function measure(RenderedDocument $document): array
    {
        // QR berposisi tetap tidak ikut mengukur: ia tidak memakan tempat di zona, dan kotaknya yang
        // keluar dari lebar halaman akan membuat probe diperkecil (shrink-to-fit).
        $header = is_string($document->headerHeight()) ? $this->zoneContent($this->pullFixedQr((string) $document->headerHtml())[0]) : null;
        $footer = is_string($document->footerHeight()) ? $this->zoneContent($this->pullFixedQr((string) $document->footerHtml())[0]) : null;
        $watermark = $document->watermark()->isEmpty() ? null : $document->watermark()->text;

        if ($header === null && $footer === null && $watermark === null) {
            return self::NO_MEASUREMENTS;
        }

        $page = $document->pageSetup();
        $probe = '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><style>'
            .$document->css()
            .sprintf('@page{size:%s 2000mm;margin:0}', Mm::css($page->widthMm()))
            .sprintf('.db-probe{width:%s;margin-left:%s}', Mm::css($page->contentWidthMm()), Mm::css($page->margin->left))
            // Angka sementara menjaga tinggi zona tetap stabil, seperti di paginator.
            .'.db-fagus-page::after,.db-fagus-pages::after{content:"0"}'
            .'</style></head><body><div class="doc-root">'
            .($header === null ? '' : '<div id="db-probe-header" class="db-probe doc-zone">'.$header.'</div>')
            .($footer === null ? '' : '<div id="db-probe-footer" class="db-probe doc-zone">'.$footer.'</div>')
            .($watermark === null ? '' : sprintf(
                '<span id="db-probe-watermark" style="font-size:%dpt;font-weight:bold;line-height:1;white-space:nowrap">%s</span>',
                self::WATERMARK_MAX_PT,
                htmlspecialchars($watermark, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ))
            .'</div></body></html>';

        $layout = $this->fagus($probe)->reportLayout()->render($this->engine())->layout();

        return [
            'header' => $this->heightMm($layout->element('db-probe-header')),
            'footer' => $this->heightMm($layout->element('db-probe-footer')),
            'watermarkPt' => $this->watermarkSize($document, $layout->element('db-probe-watermark')),
            'anchors' => [],
        ];
    }

    private function heightMm(?Element $element): ?float
    {
        $box = $element?->boxes[0] ?? null;

        return $box === null ? null : $box->height * self::PT_TO_MM;
    }

    /** Sama dengan fitWatermarkSize() di paginate-dom.mjs. */
    private function watermarkSize(RenderedDocument $document, ?Element $element): ?float
    {
        $box = $element?->boxes[0] ?? null;

        if ($box === null) {
            return null;
        }

        $page = $document->pageSetup();
        $maxLength = min($page->widthMm(), $page->heightMm()) / self::PT_TO_MM;
        $shift = sin(M_PI / 4);

        for ($size = self::WATERMARK_MAX_PT; $size > 1; $size--) {
            if (($box->width * $size) / self::WATERMARK_MAX_PT <= $maxLength - $shift * $size) {
                return (float) $size;
            }
        }

        return 1.0;
    }

    private function fagus(string $html): Document
    {
        return Fagus::html($html)->resolver(fn (string $url): ?string => $this->localImage($url));
    }

    /**
     * Hanya berkas lokal yang ditunjuk ImageResolver (src yang sudah lolos ImageSourcePolicy).
     * URL lain tidak dijawab dan tidak diambil dari jaringan.
     */
    private function localImage(string $url): ?string
    {
        $path = $this->images?->resolve($url);

        if ($path === null || $path === $url || ! is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    /**
     * Satu pekerja per instance, dipakai ulang antardokumen. Font paket (Liberation, Almarai) yang
     * dipakai: Fagus tidak membaca font sistem, sehingga hasilnya sama di setiap mesin.
     */
    private function engine(): Engine
    {
        return $this->engine ??= new Engine(
            binary: $this->binary,
            fontDirectories: [dirname(AssetLoader::path('fonts/liberation/LiberationSerif-Regular.ttf'), 2)],
            sansSerif: 'Liberation Sans',
            serif: 'Liberation Serif',
            monospace: 'Liberation Mono',
            timeout: $this->timeoutSeconds,
            sandbox: $this->sandbox,
        );
    }
}
