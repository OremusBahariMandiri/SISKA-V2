<?php

namespace App\Services;

use Carbon\Carbon;
use PhpOffice\PhpPresentation\DocumentLayout;
use PhpOffice\PhpPresentation\IOFactory;
use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\Shape\Chart;
use PhpOffice\PhpPresentation\Shape\Chart\Series;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Bar;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Doughnut;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Pie;
use PhpOffice\PhpPresentation\Slide\Background\Color as BgColor;
use PhpOffice\PhpPresentation\Style\Alignment;
use PhpOffice\PhpPresentation\Style\Border;
use PhpOffice\PhpPresentation\Style\Color;
use PhpOffice\PhpPresentation\Style\Fill;

class SiskaPresentation
{
    // Palette warna (hex tanpa #)
    const BLUE    = '1A6FCF';
    const TEAL    = '0D9488';
    const INDIGO  = '4C6EF5';
    const CYAN    = '0891B2';
    const ORANGE  = 'D97706';
    const RED     = 'DC2626';
    const PURPLE  = '7C3AED';
    const GREEN   = '059669';
    const DARK    = '1E293B';
    const WHITE   = 'FFFFFF';
    const MUTED   = '64748B';
    const LIGHT   = 'F8FAFC';

    const PALETTE = [
        '1A6FCF','0D9488','4C6EF5','0891B2','D97706','DC2626',
        '7C3AED','059669','F59E0B','6366F1','14B8A6','EC4899',
    ];

    const STAT_BG = [
        'total'    => '1E293B',
        'aktif'    => '047857',
        'nonaktif' => 'B91C1C',
        'calon'    => 'B45309',
        'laki'     => '1D4ED8',
        'wanita'   => '7E22CE',
    ];

    private PhpPresentation $prs;
    private array $data;
    private array $sections;
    private array $filters;

    // A4 Landscape dalam EMU: 27.94cm x 20.96cm
    // 1 cm = 360000 EMU
    const W = 10065600; // 27.96 cm
    const H = 7560000;  // 21.0 cm

    public function __construct(array $data, array $sections, array $filters)
    {
        $this->data     = $data;
        $this->sections = $sections;
        $this->filters  = $filters;
        $this->prs      = new PhpPresentation();
        $this->prs->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_A4, true);
    }

    // ── ENTRY POINT ──────────────────────────────────────

    public function build(): string
    {
        $this->prs->removeSlideByIndex(0);

        $this->slideCover();
        if (in_array('statistik',      $this->sections)) $this->slideStatistik();
        if (in_array('per_pt',         $this->sections)) $this->slidePerPT();
        if (in_array('bidang_usaha',   $this->sections)) $this->slideBidangUsaha();
        if (in_array('wilayah',        $this->sections)) $this->slideWilayah();
        if (in_array('area_kerja',     $this->sections)) $this->slideAreaKerja();
        if (in_array('departemen',     $this->sections)) $this->slideDepartemen();
        if (in_array('kontrak',        $this->sections)) $this->slideKontrak();
        if (in_array('jabatan',        $this->sections)) $this->slideJabatan();
        if (in_array('matrix_wilayah', $this->sections)) $this->slideMatrixWilayah();
        if (in_array('matrix_pt',      $this->sections)) $this->slideMatrixPT();

        $dir = storage_path('app/temp');
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $path = $dir . '/siska_' . uniqid() . '.pptx';

        IOFactory::createWriter($this->prs, 'PowerPoint2007')->save($path);
        return $path;
    }

    // ── LOW-LEVEL HELPERS ────────────────────────────────

    /** cm → EMU */
    private function e(float $cm): int
    {
        return (int) round($cm * 360000);
    }

    private function fmt(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /** Buat slide baru dengan background putih */
    private function newSlide(): \PhpOffice\PhpPresentation\Slide
    {
        $slide = $this->prs->createSlide();
        $slide->setBackground(
            (new BgColor())->setColor(new Color('FF' . self::WHITE))
        );
        return $slide;
    }

    /**
     * Tambah RichText shape
     * @return \PhpOffice\PhpPresentation\Shape\RichText
     */
    private function shape(
        \PhpOffice\PhpPresentation\Slide $slide,
        float $x, float $y, float $w, float $h,
        ?string $bgHex = null
    ) {
        $s = $slide->createRichTextShape();
        $s->setOffsetX($this->e($x))
          ->setOffsetY($this->e($y))
          ->setWidth($this->e($w))
          ->setHeight($this->e($h));

        if ($bgHex !== null) {
            $s->getFill()
              ->setFillType(Fill::FILL_SOLID)
              ->setStartColor(new Color('FF' . $bgHex));
        } else {
            $s->getFill()->setFillType(Fill::FILL_NONE);
        }
        // Hilangkan border shape
        $s->getBorder()->setLineStyle(Border::LINE_NONE);
        return $s;
    }

    /**
     * Tambah satu baris teks ke shape (append paragraph)
     * Kita pakai createParagraph() lalu createTextRun()
     */
    private function addText(
        $shape,
        string $text,
        int $size,
        string $colorHex,
        bool $bold = false,
        bool $italic = false,
        string $hAlign = Alignment::HORIZONTAL_LEFT,
        string $vAlign = Alignment::VERTICAL_CENTER,
        float $marginLeft = 0
    ): void {
        $para = $shape->createParagraph();
        $para->getAlignment()
             ->setHorizontal($hAlign)
             ->setVertical($vAlign)
             ->setMarginLeft((int) $marginLeft);

        $run = $para->createTextRun($text);
        $run->getFont()
            ->setName('Calibri')
            ->setSize($size)
            ->setBold($bold)
            ->setItalic($italic)
            ->setColor(new Color('FF' . $colorHex));
    }

    /** Header bar berwarna penuh di atas slide */
    private function header(
        \PhpOffice\PhpPresentation\Slide $slide,
        string $title,
        string $colorHex,
        float $h = 1.1
    ): void {
        $s = $this->shape($slide, 0, 0, 27.94, $h, $colorHex);
        $this->addText($s, '  ' . $title, 18, self::WHITE, true,
            false, Alignment::HORIZONTAL_LEFT, Alignment::VERTICAL_CENTER);
    }

    /** Info filter aktif */
    private function filterBar(
        \PhpOffice\PhpPresentation\Slide $slide,
        float $y = 1.15
    ): void {
        $parts = [];
        $f = $this->filters;
        if (!empty($f['perusahaan_label'])) $parts[] = 'PT: ' . $f['perusahaan_label'];
        if (!empty($f['wilker']))           $parts[] = 'Wilayah: ' . $f['wilker'];
        if (!empty($f['area_label']))       $parts[] = 'Area: ' . $f['area_label'];
        if (!empty($f['status']))           $parts[] = 'Status: ' . $f['status'];
        if (!empty($f['kontrak_label']))    $parts[] = 'Kontrak: ' . $f['kontrak_label'];
        if (!empty($f['departemen']))       $parts[] = 'Dept: ' . $f['departemen'];
        if (!empty($f['tgl_masuk_dari']))   $parts[] = 'Masuk dari: ' . $f['tgl_masuk_dari'];
        if (!empty($f['tgl_masuk_sampai'])) $parts[] = 'Masuk s/d: ' . $f['tgl_masuk_sampai'];
        if (!empty($f['tgl_phk_dari']))     $parts[] = 'PHK dari: ' . $f['tgl_phk_dari'];
        if (!empty($f['tgl_phk_sampai']))   $parts[] = 'PHK s/d: ' . $f['tgl_phk_sampai'];

        $text = empty($parts) ? 'Filter: Semua Data' : 'Filter: ' . implode('  |  ', $parts);

        $s = $this->shape($slide, 0.47, $y, 27.0, 0.55, 'F1F5F9');
        $this->addText($s, $text, 8, self::MUTED, false, true,
            Alignment::HORIZONTAL_LEFT, Alignment::VERTICAL_CENTER, 8);
    }

    /** Footer kecil di pojok kanan bawah */
    private function footer(
        \PhpOffice\PhpPresentation\Slide $slide,
        string $label
    ): void {
        $s = $this->shape($slide, 0.47, 19.9, 27.0, 0.5);
        $this->addText($s, 'SISKA  |  ' . $label, 7, self::MUTED,
            false, false, Alignment::HORIZONTAL_RIGHT);
    }

    /**
     * Buat stat card berwarna
     */
    private function statCard(
        \PhpOffice\PhpPresentation\Slide $slide,
        float $x, float $y, float $w, float $h,
        string $value, string $label, string $bgHex
    ): void {
        // Card background
        $card = $this->shape($slide, $x, $y, $w, $h, $bgHex);
        // Kosongkan teks di card itu sendiri (butuh paragraf agar tidak error)
        $card->createParagraph();

        // Angka besar
        $vShape = $this->shape($slide, $x + 0.25, $y + 0.25, $w - 0.5, 1.3);
        $this->addText($vShape, $value, 28, self::WHITE, true);

        // Label
        $lShape = $this->shape($slide, $x + 0.25, $y + 1.6, $w - 0.5, 0.7);
        $this->addText($lShape, $label, 10, 'CCCCCC');
    }

    /**
     * Buat tabel sederhana
     * $colWidths dalam cm, total harus <= 27.0
     */
    private function table(
        \PhpOffice\PhpPresentation\Slide $slide,
        array  $headers,
        array  $rows,
        array  $colWidths,
        float  $offsetY,
        string $headerBg = '1A6FCF',
        float  $maxH = 18.0,
        float  $rowH = 0.62
    ): void {
        $cols  = count($headers);
        $table = $slide->createTableShape($cols);
        $table->setOffsetX($this->e(0.47))
              ->setOffsetY($this->e($offsetY))
              ->setWidth($this->e(array_sum($colWidths)));

        // ── Header row ──
        $hRow = $table->createRow();
        $hRow->setHeight($this->e(0.68));
        foreach ($headers as $ci => $hdr) {
            $cell = $hRow->getCell($ci);

            $cell->getFill()
                 ->setFillType(Fill::FILL_SOLID)
                 ->setStartColor(new Color('FF' . $headerBg));

            // Semua border none
            foreach (['getBottom','getTop','getLeft','getRight'] as $side) {
                $cell->getBorders()->{$side}()
                     ->setLineStyle(Border::LINE_NONE);
            }

            $para = $cell->createParagraph();
            $para->getAlignment()
                 ->setHorizontal($ci === 0 ? Alignment::HORIZONTAL_LEFT : Alignment::HORIZONTAL_CENTER)
                 ->setMarginLeft(5)
                 ->setMarginRight(3);
            $run = $para->createTextRun((string) $hdr);
            $run->getFont()
                ->setName('Calibri')->setSize(9)
                ->setBold(true)
                ->setColor(new Color('FF' . self::WHITE));
        }

        // ── Data rows ──
        $maxRows = max(1, (int) floor(($maxH - 0.68) / $rowH));
        $rows    = array_slice($rows, 0, $maxRows);

        foreach ($rows as $ri => $rowData) {
            $row = $table->createRow();
            $row->setHeight($this->e($rowH));
            $bgHex = ($ri % 2 === 0) ? self::WHITE : 'F8FAFC';

            foreach ((array) $rowData as $ci => $val) {
                if ($ci >= $cols) break;
                $cell = $row->getCell($ci);

                $cell->getFill()
                     ->setFillType(Fill::FILL_SOLID)
                     ->setStartColor(new Color('FF' . $bgHex));

                // Hanya border bawah (divider ringan)
                $cell->getBorders()->getBottom()
                     ->setLineStyle(Border::LINE_SINGLE)
                     ->setLineWidth(0.5)
                     ->setColor(new Color('FFE2E8F0'));
                foreach (['getTop','getLeft','getRight'] as $side) {
                    $cell->getBorders()->{$side}()
                         ->setLineStyle(Border::LINE_NONE);
                }

                $para = $cell->createParagraph();
                $para->getAlignment()
                     ->setHorizontal($ci === 0 ? Alignment::HORIZONTAL_LEFT : Alignment::HORIZONTAL_CENTER)
                     ->setMarginLeft(5)
                     ->setMarginRight(3)
                     ->setMarginTop(1)
                     ->setMarginBottom(1);
                $run = $para->createTextRun((string) $val);
                $run->getFont()
                    ->setName('Calibri')->setSize(9)
                    ->setBold($ci === 0)
                    ->setColor(new Color('FF' . self::DARK));
            }
        }
    }

    /**
     * Set warna per data-point pada Series menggunakan API yang benar
     */
    private function colorSeries(Series $series, array $palette, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $hex = $palette[$i % count($palette)];
            $series->getDataPointFill($i)
                   ->setFillType(Fill::FILL_SOLID)
                   ->setStartColor(new Color('FF' . $hex));
        }
    }

    /** Bar chart (horizontal atau vertical) */
    private function barChart(
        \PhpOffice\PhpPresentation\Slide $slide,
        array  $labels,
        array  $values,
        float  $x, float $y, float $w, float $h,
        bool   $horizontal = true,
        array  $palette = []
    ): void {
        if (empty($labels)) return;
        $palette = $palette ?: self::PALETTE;

        $bar = new Bar();
        $bar->setBarDirection(
            $horizontal ? Bar::DIRECTION_HORIZONTAL : Bar::DIRECTION_VERTICAL
        );

        $data   = array_combine($labels, array_map('strval', $values));
        $series = new Series('Data', $data);
        $series->setShowValue(true);
        $this->colorSeries($series, $palette, count($labels));
        $bar->addSeries($series);

        $chart = $slide->createChartShape();
        $chart->setOffsetX($this->e($x))
              ->setOffsetY($this->e($y))
              ->setWidth($this->e($w))
              ->setHeight($this->e($h));
        $chart->getPlotArea()->setType($bar);
        $chart->getLegend()->setVisible(false);
        $chart->getTitle()->setVisible(false);
    }

    /** Pie / Doughnut chart */
    private function pieChart(
        \PhpOffice\PhpPresentation\Slide $slide,
        array  $labels,
        array  $values,
        float  $x, float $y, float $w, float $h,
        bool   $doughnut = false,
        array  $palette = []
    ): void {
        if (empty($labels)) return;
        $palette = $palette ?: self::PALETTE;

        $type = $doughnut ? new Doughnut() : new Pie();
        $data   = array_combine($labels, array_map('strval', $values));
        $series = new Series('Data', $data);
        $series->setShowPercentage(true);
        $series->setShowValue(false);
        $this->colorSeries($series, $palette, count($labels));
        $type->addSeries($series);

        $chart = $slide->createChartShape();
        $chart->setOffsetX($this->e($x))
              ->setOffsetY($this->e($y))
              ->setWidth($this->e($w))
              ->setHeight($this->e($h));
        $chart->getPlotArea()->setType($type);
        $chart->getLegend()->setVisible(true);
        $chart->getTitle()->setVisible(false);
    }

    // ── SLIDES ───────────────────────────────────────────

    private function slideCover(): void
    {
        $slide = $this->newSlide();

        // Top dark block
        $top = $this->shape($slide, 0, 0, 27.94, 13.0, self::DARK);
        $top->createParagraph();

        // Blue accent strip (full width block — bukan stripe dekorasi)
        $accent = $this->shape($slide, 0, 13.0, 27.94, 0.7, self::BLUE);
        $accent->createParagraph();

        // Judul
        $t = $this->shape($slide, 1.5, 3.5, 24.94, 2.8);
        $this->addText($t, 'Ringkasan SISKA', 38, self::WHITE, true);

        // Subtitle
        $s = $this->shape($slide, 1.5, 6.8, 24.94, 1.0);
        $this->addText($s, 'Sistem Informasi Kepegawaian', 15, 'AAAAAA');

        // Tanggal
        $d = $this->shape($slide, 1.5, 8.1, 24.94, 0.8);
        $this->addText($d, 'Diekspor: ' . Carbon::now()->locale('id')->isoFormat('D MMMM YYYY, HH:mm'), 11, '888888');

        // Total karyawan
        $tot = $this->shape($slide, 1.5, 13.9, 12.0, 1.5);
        $this->addText($tot, 'Total Karyawan', 12, self::MUTED);
        $tot2 = $this->shape($slide, 1.5, 14.7, 12.0, 1.5);
        $this->addText($tot2, $this->fmt((int)$this->data['totalKaryawan']), 28, self::BLUE, true);

        // Filter
        $this->filterBar($slide, 16.5);
    }

    private function slideStatistik(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Statistik Utama Karyawan', self::DARK);
        $this->filterBar($slide);

        $cards = [
            [$this->fmt((int)$this->data['totalKaryawan']),  'Total Karyawan',  self::STAT_BG['total']],
            [$this->fmt((int)$this->data['statAktif']),      'Aktif',           self::STAT_BG['aktif']],
            [$this->fmt((int)$this->data['statNonAktif']),   'Non-Aktif',       self::STAT_BG['nonaktif']],
            [$this->fmt((int)$this->data['statCalon']),      'Calon',           self::STAT_BG['calon']],
            [$this->fmt((int)$this->data['statLakiLaki']),   'Laki-laki',       self::STAT_BG['laki']],
            [$this->fmt((int)$this->data['statPerempuan']),  'Perempuan',       self::STAT_BG['wanita']],
        ];

        $cw = 4.0; $ch = 3.0; $gap = 0.57; $sx = 0.5; $sy = 1.9;
        foreach ($cards as $i => [$val, $lbl, $bg]) {
            $col = $i % 3;
            $row = (int)floor($i / 3);
            $this->statCard(
                $slide,
                $sx + $col * ($cw + $gap),
                $sy + $row * ($ch + $gap),
                $cw, $ch, $val, $lbl, $bg
            );
        }

        $total = (int)$this->data['totalKaryawan'];
        $pctA  = $total > 0 ? round($this->data['statAktif'] / $total * 100, 1) : 0;
        $pctL  = $total > 0 ? round($this->data['statLakiLaki'] / $total * 100, 1) : 0;
        $note  = $this->shape($slide, 0.5, 15.7, 26.94, 0.7);
        $this->addText($note, "Tingkat aktif: {$pctA}%   |   Komposisi L/P: {$pctL}% / " . (100 - $pctL) . '%', 10, self::MUTED);

        $this->footer($slide, 'Statistik Utama');
    }

    private function slidePerPT(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Jumlah Karyawan per Perusahaan (PT)', self::BLUE);
        $this->filterBar($slide);

        $total   = (int)$this->data['totalKaryawan'];
        $headers = ['Perusahaan', 'Bidang Usaha', 'Jumlah', '%'];
        $rows = [];
        foreach ($this->data['perPT'] as $item) {
            $pct    = $total > 0 ? round($item['jumlah'] / $total * 100, 1) : 0;
            $rows[] = [$item['singkatan'] . ' — ' . $item['label'], $item['bidang'], $this->fmt($item['jumlah']), $pct . '%'];
        }
        $this->table($slide, $headers, $rows, [8.5, 4.5, 2.5, 1.5], 1.85, self::BLUE);

        $labels = array_map(fn($r) => $r['singkatan'], array_slice($this->data['perPT']->toArray(), 0, 10));
        $values = array_map(fn($r) => $r['jumlah'],    array_slice($this->data['perPT']->toArray(), 0, 10));
        $this->barChart($slide, $labels, $values, 18.0, 1.85, 9.4, 17.5, true);

        $this->footer($slide, 'Per Perusahaan');
    }

    private function slideBidangUsaha(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Pembagian per Bidang Usaha', self::TEAL);
        $this->filterBar($slide);

        $total   = (int)$this->data['totalKaryawan'];
        $headers = ['Bidang Usaha', 'Jumlah', '%'];
        $rows = [];
        foreach ($this->data['perBidangUsaha'] as $item) {
            $pct    = $total > 0 ? round($item['jumlah'] / $total * 100, 1) : 0;
            $rows[] = [$item['label'], $this->fmt($item['jumlah']), $pct . '%'];
        }
        $this->table($slide, $headers, $rows, [11.0, 3.5, 2.5], 1.85, self::TEAL);

        $labels = array_map(fn($r) => $r['label'],  $this->data['perBidangUsaha']->toArray());
        $values = array_map(fn($r) => $r['jumlah'], $this->data['perBidangUsaha']->toArray());
        $this->pieChart($slide, $labels, $values, 17.5, 2.5, 9.9, 9.0, true);

        $this->footer($slide, 'Bidang Usaha');
    }

    private function slideWilayah(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Wilayah Kerja', self::INDIGO);
        $this->filterBar($slide);

        $total   = (int)$this->data['totalKaryawan'];
        $headers = ['Wilayah Kerja', 'Jumlah', '%'];
        $rows = [];
        foreach ($this->data['perPusatCabang'] as $item) {
            $pct    = $total > 0 ? round($item['jumlah'] / $total * 100, 1) : 0;
            $rows[] = [$item['label'], $this->fmt($item['jumlah']), $pct . '%'];
        }
        $this->table($slide, $headers, $rows, [11.0, 3.5, 2.5], 1.85, self::INDIGO);

        $labels = array_map(fn($r) => $r['label'],  $this->data['perPusatCabang']->toArray());
        $values = array_map(fn($r) => $r['jumlah'], $this->data['perPusatCabang']->toArray());
        $palette = ['4C6EF5','6366F1','818CF8','A5B4FC','C7D2FE','93C5FD'];
        $this->pieChart($slide, $labels, $values, 17.5, 2.5, 9.9, 9.0, false, $palette);

        $this->footer($slide, 'Wilayah Kerja');
    }

    private function slideAreaKerja(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Area Kerja', self::CYAN);
        $this->filterBar($slide);

        $headers = ['Area Kerja', 'Wilayah', 'Jumlah'];
        $rows = [];
        foreach ($this->data['perUnitKerja'] as $item) {
            $rows[] = [$item['label'], $item['wilayah'], $this->fmt($item['jumlah'])];
        }
        $this->table($slide, $headers, $rows, [10.0, 7.0, 2.5], 1.85, self::CYAN);

        $top    = array_slice($this->data['perUnitKerja']->toArray(), 0, 12);
        $labels = array_map(fn($r) => $r['label'],  $top);
        $values = array_map(fn($r) => $r['jumlah'], $top);
        $this->barChart($slide, $labels, $values, 20.0, 1.85, 7.4, 17.5, true, [self::CYAN]);

        $this->footer($slide, 'Area Kerja');
    }

    private function slideDepartemen(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Per Departemen', self::ORANGE);
        $this->filterBar($slide);

        $total   = (int)$this->data['totalKaryawan'];
        $headers = ['Departemen', 'Singkatan', 'Jumlah', '%'];
        $rows = [];
        foreach ($this->data['perDepartemen'] as $item) {
            $pct    = $total > 0 ? round($item['jumlah'] / $total * 100, 1) : 0;
            $rows[] = [$item['label'], $item['singkatan'], $this->fmt($item['jumlah']), $pct . '%'];
        }
        $this->table($slide, $headers, $rows, [9.0, 3.5, 2.5, 2.0], 1.85, self::ORANGE);

        $top    = array_slice($this->data['perDepartemen']->toArray(), 0, 10);
        $labels = array_map(fn($r) => $r['singkatan'], $top);
        $values = array_map(fn($r) => $r['jumlah'],    $top);
        $this->barChart($slide, $labels, $values, 17.5, 1.85, 9.9, 17.5, true);

        $this->footer($slide, 'Per Departemen');
    }

    private function slideKontrak(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Tipe Kontrak Kerja', self::RED);
        $this->filterBar($slide);

        $total   = (int)$this->data['totalKaryawan'];
        $headers = ['Kontrak', 'Kode', 'Jumlah', '%'];
        $rows = [];
        foreach ($this->data['perKontrak'] as $item) {
            $pct    = $total > 0 ? round($item['jumlah'] / $total * 100, 1) : 0;
            $rows[] = [$item['label'], $item['kode'], $this->fmt($item['jumlah']), $pct . '%'];
        }
        $this->table($slide, $headers, $rows, [10.0, 3.5, 2.5, 1.5], 1.85, self::RED);

        $palette = [self::RED, self::ORANGE, self::GREEN, self::BLUE, self::PURPLE, self::CYAN];
        $labels  = array_map(fn($r) => $r['kode'],   $this->data['perKontrak']->toArray());
        $values  = array_map(fn($r) => $r['jumlah'], $this->data['perKontrak']->toArray());
        $this->pieChart($slide, $labels, $values, 17.5, 2.5, 9.9, 9.0, true, $palette);

        $this->footer($slide, 'Tipe Kontrak');
    }

    private function slideJabatan(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Pembagian per Jabatan (Top 20)', self::PURPLE);
        $this->filterBar($slide);

        $headers = ['#', 'Jabatan', 'Departemen', 'Jumlah'];
        $rows    = [];
        foreach (array_slice($this->data['perJabatan']->toArray(), 0, 20) as $i => $item) {
            $rows[] = [(string)($i + 1), $item['label'], $item['departemen'], $this->fmt($item['jumlah'])];
        }
        $this->table($slide, $headers, $rows, [1.0, 9.0, 6.0, 2.5], 1.85, self::PURPLE, 18.5, 0.55);

        $this->footer($slide, 'Per Jabatan');
    }

    private function slideMatrixWilayah(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Matrix Departemen × Wilayah Kerja', self::TEAL);
        $this->filterBar($slide);

        $matrix    = $this->data['depWilayahMatrix'];
        $allWilayah = $this->data['allWilayah']->toArray();

        if ($matrix->isEmpty()) {
            $this->footer($slide, 'Matrix Wilayah');
            return;
        }

        // Header: Departemen + tiap wilayah (disingkat) + Total
        $wCount  = count($allWilayah);
        $depW    = 5.5;
        $totW    = 2.0;
        $remW    = 27.0 - $depW - $totW - 0.47;
        $perW    = $wCount > 0 ? max(1.5, round($remW / $wCount, 1)) : 2.0;

        $headers   = ['Departemen'];
        $colWidths = [$depW];
        foreach ($allWilayah as $w) {
            $headers[]   = strlen($w) > 9 ? substr($w, 0, 8) . '.' : $w;
            $colWidths[] = $perW;
        }
        $headers[]   = 'Total';
        $colWidths[] = $totW;

        $rows = [];
        foreach ($matrix as $row) {
            $r   = [strlen($row['departemen']) > 20 ? substr($row['departemen'], 0, 18) . '..' : $row['departemen']];
            foreach ($allWilayah as $w) {
                $cnt = $row['wilayah'][$w] ?? 0;
                $r[] = $cnt > 0 ? $this->fmt($cnt) : '—';
            }
            $r[]    = $this->fmt($row['total']);
            $rows[] = $r;
        }

        $this->table($slide, $headers, $rows, $colWidths, 1.85, self::TEAL, 18.5, 0.58);
        $this->footer($slide, 'Matrix Wilayah');
    }

    private function slideMatrixPT(): void
    {
        $slide = $this->newSlide();
        $this->header($slide, 'Matrix Departemen × Perusahaan (PT)', self::INDIGO);
        $this->filterBar($slide);

        $matrix = $this->data['depPTMatrix'];
        $allPT  = $this->data['allPT'];

        if ($matrix->isEmpty()) {
            $this->footer($slide, 'Matrix PT');
            return;
        }

        $ptCount   = count($allPT);
        $depW      = 5.5;
        $totW      = 2.0;
        $remW      = 27.0 - $depW - $totW - 0.47;
        $perW      = $ptCount > 0 ? max(1.5, round($remW / $ptCount, 1)) : 2.5;

        $headers   = ['Departemen'];
        $colWidths = [$depW];
        foreach ($allPT as $pt) {
            $headers[]   = $pt['singkatan'];
            $colWidths[] = $perW;
        }
        $headers[]   = 'Total';
        $colWidths[] = $totW;

        $rows = [];
        foreach ($matrix as $row) {
            $r = [strlen($row['departemen']) > 20 ? substr($row['departemen'], 0, 18) . '..' : $row['departemen']];
            foreach ($allPT as $pt) {
                $cnt = $row['pt'][$pt['singkatan']]['jumlah'] ?? 0;
                $r[] = $cnt > 0 ? $this->fmt($cnt) : '—';
            }
            $r[]    = $this->fmt($row['total']);
            $rows[] = $r;
        }

        $this->table($slide, $headers, $rows, $colWidths, 1.85, self::INDIGO, 18.5, 0.58);
        $this->footer($slide, 'Matrix PT');
    }
}