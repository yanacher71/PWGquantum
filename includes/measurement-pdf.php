<?php
declare(strict_types=1);

/** Small stream-based PDF writer for the hosting plan's stock PHP runtime. */
final class PwgMeasurementPdf {
    private $file;
    private array $offsets = [];
    private array $pages = [];
    private array $attachments = [];
    private int $next = 5;

    public function __construct() {
        $this->file = tmpfile();
        if ($this->file === false) throw new RuntimeException('Could not open temporary PDF storage.');
        $this->write("%PDF-1.7\n%\xE2\xE3\xCF\xD3\n");
        $this->obj(3, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>');
        $this->obj(4, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>');
    }
    private function write(string $bytes): void {
        if (fwrite($this->file, $bytes) !== strlen($bytes)) throw new RuntimeException('Could not write PDF.');
    }
    private function obj(int $id, string $body): void {
        $this->offsets[$id] = ftell($this->file);
        $this->write("$id 0 obj\n" . $body . "\nendobj\n");
    }
    private function stream(string $bytes, string $extra = ''): int {
        $id = $this->next++;
        $compressed = gzcompress($bytes, 5);
        if ($compressed === false) throw new RuntimeException('Could not compress PDF stream.');
        $this->obj($id, '<< /Length ' . strlen($compressed) . ' /Filter /FlateDecode ' . $extra . " >>\nstream\n" . $compressed . "\nendstream");
        return $id;
    }
    public static function literal(string $value): string {
        $clean = function_exists('iconv') ? @iconv('UTF-8', 'Windows-1252//TRANSLIT', $value) : false;
        if ($clean === false) $clean = preg_replace('/[^\x20-\x7e]/','?',$value) ?? '';
        return '(' . strtr($clean,['\\'=>'\\\\','('=>'\\(',')'=>'\\)',"\r"=>' ',"\n"=>' ',"\t"=>' ']) . ')';
    }
    public static function text(int $x, int $y, int $size, string $value, bool $bold = false): string {
        return sprintf("BT /%s %d Tf 1 0 0 1 %d %d Tm %s Tj ET\n", $bold ? 'F2' : 'F1',$size,$x,$y,self::literal($value));
    }
    public function page(string $bytes): void {
        $body = $this->stream($bytes);
        $id = $this->next++;
        $this->obj($id, "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents $body 0 R >>");
        $this->pages[] = "$id 0 R";
    }
    public function attachCsv(string $name, string $bytes): void {
        $data = $this->stream($bytes, '/Type /EmbeddedFile /Subtype /text#2Fcsv');
        $id = $this->next++; $name = self::literal($name);
        $this->obj($id, "<< /Type /Filespec /F $name /UF $name /Desc (Published measurement series) /EF << /F $data 0 R >> >>");
        $this->attachments[$name] = "$id 0 R";
    }
    public function download(): never {
        $this->obj(2, '<< /Type /Pages /Kids [' . implode(' ',$this->pages) . '] /Count ' . count($this->pages) . ' >>');
        ksort($this->attachments, SORT_STRING);
        $names = [];
        foreach ($this->attachments as $name=>$id) $names[] = "$name $id";
        $embedded = $names ? ' /Names << /EmbeddedFiles << /Names [' . implode(' ', $names) . '] >> >>' : '';
        $this->obj(1, '<< /Type /Catalog /Pages 2 0 R' . $embedded . ' >>');
        $xref = ftell($this->file);
        $this->write("xref\n0 " . $this->next . "\n0000000000 65535 f \n");
        for ($i=1; $i<$this->next; $i++) $this->write(sprintf("%010d 00000 n \n", $this->offsets[$i]));
        $this->write("trailer\n<< /Size " . $this->next . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n");
        $size = ftell($this->file);
        rewind($this->file);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="PWG-cable-measurements.pdf"');
        header('Content-Length: ' . $size);
        fpassthru($this->file);
        fclose($this->file);
        exit;
    }
}

function pwg_pdf_series_names(): array {
    return [
        'tdr'=>['TDR impedance','Time (ns)','Impedance (ohms)','ns','ohm'],
        's11'=>['S11 reflection','Frequency (GHz)','Magnitude (dB)','GHz','dB'],
        's22'=>['S22 reflection','Frequency (GHz)','Magnitude (dB)','GHz','dB'],
    ];
}

function pwg_pdf_number(float $value): string { return sprintf('%.6g',$value); }

/** Plot one published series. At most two values per horizontal bin preserve peaks
 * on long traces; the original numeric samples are embedded separately. */
function pwg_pdf_plot(array $series, array $label, int $top): string {
    $xmin=INF; $xmax=-INF; $ymin=INF; $ymax=-INF;
    foreach ($series as $point) {
        if (!is_array($point) || !is_numeric($point[0] ?? null) || !is_finite((float)$point[0])) continue;
        $xmin=min($xmin,(float)$point[0]); $xmax=max($xmax,(float)$point[0]);
        if (is_numeric($point[1] ?? null) && is_finite((float)$point[1])) {
            $ymin=min($ymin,(float)$point[1]); $ymax=max($ymax,(float)$point[1]);
        }
    }
    $out=PwgMeasurementPdf::text(42,$top,13,$label[0],true);
    if (!is_finite($ymin) || $xmin===INF) return $out . PwgMeasurementPdf::text(42,$top-25,10,'No finite values available.');
    if ($xmax===$xmin) { $xmin-=0.5; $xmax+=0.5; }
    if ($ymax===$ymin) { $ymin-=0.5; $ymax+=0.5; }
    if (!is_finite($xmax-$xmin) || !is_finite($ymax-$ymin)) return $out . PwgMeasurementPdf::text(42,$top-25,10,'The measurement range is not displayable.');
    $left=103; $bottom=$top-135; $width=455; $height=107;
    $out .= PwgMeasurementPdf::text(42,$top-18,9,$label[2]);
    for ($i=0;$i<=4;$i++) {
        $x=$left+$width*$i/4; $y=$bottom+$height*$i/4;
        $out .= sprintf("0.88 G 0.35 w %.2F %.2F m %.2F %.2F l S %.2F %.2F m %.2F %.2F l S\n",$x,$bottom,$x,$bottom+$height,$left,$y,$left+$width,$y);
        $out .= PwgMeasurementPdf::text((int)$x-12,$bottom-13,8,pwg_pdf_number($xmin+($xmax-$xmin)*$i/4));
        $out .= PwgMeasurementPdf::text(46,(int)$y-3,8,pwg_pdf_number($ymin+($ymax-$ymin)*$i/4));
    }
    $out .= PwgMeasurementPdf::text(285,$bottom-27,9,$label[1]);
    $out .= sprintf("0.30 G 0.65 w %d %d %d %d re S 0.10 0.31 0.51 RG 0.9 w\n",$left,$bottom,$width,$height);
    if ($label[3]==='ns' && $ymin<=50 && 50<=$ymax) {
        $mean = $bottom + $height*(50-$ymin)/($ymax-$ymin);
        $out .= sprintf("q [3 3] 0 d 0.55 G %d %.2F m %d %.2F l S Q\n",$left,$mean,$left+$width,$mean);
    }
    $bin = null; $extremes=[]; $binNumber=-1; $pen=false;
    $flush = static function() use (&$out,&$extremes,&$pen,$left,$bottom,$width,$height,$xmin,$xmax,$ymin,$ymax): void {
        if (!$extremes) return;
        ksort($extremes,SORT_NUMERIC);
        foreach ($extremes as [$x,$y]) {
            $px=$left+$width*($x-$xmin)/($xmax-$xmin);
            $py=$bottom+$height*($y-$ymin)/($ymax-$ymin);
            $out .= sprintf("%.2F %.2F %s\n",$px,$py,$pen?'l':'m');
            if (!$pen) $out .= sprintf("%.2F %.2F l\n",$px+0.01,$py);
            $pen=true;
        }
        $extremes=[];
    };
    foreach ($series as $point) {
        if (!is_array($point) || !is_numeric($point[0] ?? null) || !is_numeric($point[1] ?? null)
            || !is_finite((float)$point[0]) || !is_finite((float)$point[1])) {
            $flush(); $bin=null;
            if ($pen) { $out.="S\n"; $pen=false; }
            continue;
        }
        [$x,$y]=[(float)$point[0],(float)$point[1]];
        $j=(int)floor(600*($x-$xmin)/($xmax-$xmin));
        if ($bin!==$j) { $flush(); $bin=$j; }
        $binNumber++;
        if (!$extremes) { $extremes[$binNumber]=[$x,$y]; continue; }
        $minKey=array_key_first($extremes);
        $maxKey=array_key_last($extremes);
        // With at most two entries, select extremes by Y, not by X.
        foreach ($extremes as $key=>$value) {
            if ($value[1]<$extremes[$minKey][1]) $minKey=$key;
            if ($value[1]>$extremes[$maxKey][1]) $maxKey=$key;
        }
        if ($y<$extremes[$minKey][1]) {
            if ($minKey!==$maxKey) unset($extremes[$minKey]);
            $extremes[$binNumber]=[$x,$y];
        } elseif ($y>$extremes[$maxKey][1] || count($extremes)===1) {
            if ($minKey!==$maxKey) unset($extremes[$maxKey]);
            $extremes[$binNumber]=[$x,$y];
        }
    }
    $flush();
    return $out . ($pen ? "S\n" : '');
}

function pwg_pdf_add_cable(PwgMeasurementPdf $pdf, array $cable, ?array $data): void {
    $serial=$cable['serial_number']; $series=pwg_pdf_series_names();
    $length=$cable['length_mm']!==null ? $cable['length_mm'].' mm' : 'not recorded';
    $body="0.09 0.18 0.28 rg\n" . PwgMeasurementPdf::text(42,752,19,'PWG Quantum | Cable test data',true)
        . PwgMeasurementPdf::text(42,721,14,$serial . '  |  ' . (string)$cable['model_number'],true)
        . PwgMeasurementPdf::text(42,701,10,'Length: ' . $length . '   |   Status: ' . (string)$cable['status']);
    $y=681;
    if (!empty($data['measured_at']) && is_string($data['measured_at'])) {
        $body .= PwgMeasurementPdf::text(42,$y,9,'Measured (instrument time): ' . substr($data['measured_at'],0,80)); $y-=15;
    }
    $conditions=$data['metadata']['conditions'] ?? '';
    if (is_string($conditions) && $conditions!=='') {
        $conditions=preg_replace('/\s+/u',' ',substr($conditions,0,750)) ?: '';
        $pieces=explode("\n",wordwrap('Test conditions: ' . $conditions,100,"\n",true));
        foreach (array_slice($pieces,0,4) as $line) { $body .= PwgMeasurementPdf::text(42,$y,9,$line); $y-=13; }
        if (count($pieces)>4) { $body .= PwgMeasurementPdf::text(42,$y,8,'See the cable page for full test conditions.'); $y-=12; }
    }
    $y-=12;
    $present=[];
    $csv=fopen('php://temp/maxmemory:1048576','w+b');
    if ($csv===false) throw new RuntimeException('Could not open measurement export storage.');
    fputcsv($csv,['cable_serial','series','x','x_unit','y','y_unit'],',','"','');
    foreach ($series as $key=>$label) {
        $points=$data['plots'][$key] ?? null;
        if (!is_array($points) || !$points) continue;
        $present[$key]=$points;
        $body .= pwg_pdf_plot($points,$label,$y); $y-=175;
        foreach ($points as $pair) {
            if (!is_array($pair) || !is_numeric($pair[0] ?? null) || !is_finite((float)$pair[0])) continue;
            $value=is_numeric($pair[1] ?? null) && is_finite((float)$pair[1]) ? $pair[1] : '';
            fputcsv($csv,[$serial,strtoupper($key),$pair[0],$label[3],$value,$label[4]],',','"','');
        }
    }
    if (!$present) $body .= PwgMeasurementPdf::text(42,$y,11,'No published test measurements are available for this cable.');
    else {
        $body .= PwgMeasurementPdf::text(42,42,9,'Full numeric samples included as an embedded CSV. The next page shows sample values.');
        rewind($csv); $pdf->attachCsv($serial . '-measurements.csv',(string)stream_get_contents($csv));
    }
    fclose($csv);
    $pdf->page($body);
    if (!$present) return;
    $body="0.09 0.18 0.28 rg\n" . PwgMeasurementPdf::text(42,752,17,$serial . ' | Numeric sample values',true)
        . PwgMeasurementPdf::text(42,730,9,'Evenly spaced sample indices. For all values, see the CSV attachment inside this PDF.');
    $y=700;
    foreach ($present as $key=>$points) {
        $label=$series[$key]; $count=count($points);
        $body .= PwgMeasurementPdf::text(42,$y,12,$label[0] . '  |  ' . $count . ' recorded samples',true); $y-=18;
        $body .= PwgMeasurementPdf::text(42,$y,10,$label[1],true) . PwgMeasurementPdf::text(220,$y,10,$label[2],true); $y-=14;
        $indices=[];
        for ($i=0;$i<min(10,$count);$i++) $indices[]=(int)round($i*($count-1)/max(1,min(10,$count)-1));
        foreach (array_unique($indices) as $index) {
            $pair=$points[$index] ?? null;
            if (!is_array($pair) || !is_numeric($pair[0] ?? null)) continue;
            $body .= PwgMeasurementPdf::text(42,$y,10,pwg_pdf_number((float)$pair[0]))
                . PwgMeasurementPdf::text(220,$y,10,is_numeric($pair[1] ?? null) ? pwg_pdf_number((float)$pair[1]) : 'Not available');
            $y-=13;
        }
        $y-=13;
    }
    $pdf->page($body);
}
