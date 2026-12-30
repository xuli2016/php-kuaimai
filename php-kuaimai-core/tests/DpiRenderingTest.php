<?php

declare(strict_types=1);

// picqer 2.x 在 PHP 8.5 会因内部 imagedestroy() 输出第三方弃用提示，不影响 SDK 测试结果。
error_reporting(E_ALL & ~E_DEPRECATED);

require dirname(__DIR__) . '/vendor/autoload.php';

use Kuaimai\Bean\ResponseEnvelope;
use Kuaimai\KuaimaiClient;
use Kuaimai\Request\Tspl\TsplImageRequest;
use Kuaimai\Request\Tspl\TsplInstructRequest;
use Kuaimai\Request\Tspl\TsplPdfPrintRequest;
use Kuaimai\Request\Tspl\TsplTemplatePrintRequest;
use Kuaimai\Util\HexUtils;
use Kuaimai\Util\PdfUtils;
use Kuaimai\Util\TemplateRenderer;

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf('%s: expected=%s actual=%s', $message, var_export($expected, true), var_export($actual, true)));
    }
}

function assertTrueValue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** @return array{x:int,y:int,width:int,height:int} */
function nonWhiteBounds(GdImage $image): array
{
    $minX = imagesx($image);
    $minY = imagesy($image);
    $maxX = -1;
    $maxY = -1;
    for ($y = 0; $y < imagesy($image); $y++) {
        for ($x = 0; $x < imagesx($image); $x++) {
            if ((imagecolorat($image, $x, $y) & 0xFFFFFF) !== 0xFFFFFF) {
                $minX = min($minX, $x);
                $minY = min($minY, $y);
                $maxX = max($maxX, $x);
                $maxY = max($maxY, $y);
            }
        }
    }

    return $maxX < $minX
        ? ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 0]
        : ['x' => $minX, 'y' => $minY, 'width' => $maxX - $minX + 1, 'height' => $maxY - $minY + 1];
}

function template(int $direction = 0, array $objects = []): array
{
    return [
        'tagConfig' => json_encode([
            'width' => 10,
            'height' => 20,
            'printDirection' => $direction,
        ], JSON_THROW_ON_ERROR),
        'templateData' => json_encode([
            'width' => 80,
            'viewportTransform' => [1],
            'objects' => $objects,
        ], JSON_THROW_ON_ERROR),
    ];
}

$image203 = TemplateRenderer::render(template(), []);
$image300 = TemplateRenderer::render300Dpi(template(), []);
assertSameValue(80, imagesx($image203), '203dpi canvas width');
assertSameValue(160, imagesy($image203), '203dpi canvas height');
assertSameValue(120, imagesx($image300), '300dpi canvas width');
assertSameValue(240, imagesy($image300), '300dpi canvas height');

$rotated300 = TemplateRenderer::render300Dpi(template(90), []);
assertSameValue(240, imagesx($rotated300), '300dpi rotated canvas width');
assertSameValue(120, imagesy($rotated300), '300dpi rotated canvas height');

$line = [
    'type' => 'line',
    'left' => 8,
    'top' => 16,
    'width' => 24,
    'scaleX' => 1,
    'strokeWidth' => 2,
    'angle' => 0,
];
$line203 = TemplateRenderer::render(template(0, [$line]), []);
$line300 = TemplateRenderer::render300Dpi(template(0, [$line]), []);
$bounds203 = nonWhiteBounds($line203);
$bounds300 = nonWhiteBounds($line300);
assertTrueValue(abs($bounds300['x'] - (int)round($bounds203['x'] * 1.5)) <= 1, '300dpi line x must scale by 1.5');
assertTrueValue(abs($bounds300['width'] - (int)round($bounds203['width'] * 1.5)) <= 2, '300dpi line width must scale by 1.5');
assertTrueValue($bounds300['height'] > $bounds203['height'], '300dpi fixed-dot stroke width must increase');

$components300 = TemplateRenderer::render300Dpi(template(0, [
    [
        'type' => 'rect',
        'left' => 4,
        'top' => 48,
        'width' => 24,
        'height' => 20,
        'scaleX' => 1,
        'scaleY' => 1,
        'strokeWidth' => 2,
    ],
    [
        'type' => 'ellipse',
        'left' => 36,
        'top' => 48,
        'width' => 24,
        'height' => 20,
        'scaleX' => 1,
        'scaleY' => 1,
        'strokeWidth' => 2,
    ],
    [
        'type' => 'image',
        'componentType' => 'qrcode',
        'left' => 4,
        'top' => 80,
        'width' => 28,
        'height' => 28,
        'scaleX' => 1,
        'scaleY' => 1,
        'text' => 'https://www.kuaimai.com',
    ],
    [
        'type' => 'image',
        'componentType' => 'barcode',
        'barcodeType' => 'CODE128',
        'barcodeTextPosition' => 'none',
        'left' => 36,
        'top' => 80,
        'width' => 40,
        'height' => 24,
        'scaleX' => 1,
        'scaleY' => 1,
        'text' => '123456',
    ],
]), []);
assertTrueValue(nonWhiteBounds($components300)['height'] > 80, '300dpi shapes and bitmap codes must render');

$ninePixelImage = imagecreatetruecolor(9, 1024);
$white = imagecolorallocate($ninePixelImage, 255, 255, 255);
imagefill($ninePixelImage, 0, 0, $white);
assertTrueValue(HexUtils::calculateImageSizeInKB($ninePixelImage) >= 2.0, 'bitmap size must include row byte padding');
$bitmap = implode('', HexUtils::tsplBitmapBytes($ninePixelImage, 0, 0, 3));
assertTrueValue(str_starts_with($bitmap, 'BITMAP 0,0,2,'), '9-dot image must use two bytes per row');

$invalidDpiRequest = new TsplImageRequest();
$invalidDpiRequest->sn = 'TEST-SN';
$invalidDpiRequest->bufferedImage = imagecreatetruecolor(1, 1);
$invalidDpiRequest->dpi = 600;
$invalidDpiResponse = KuaimaiClient::createClient('test-app', 'test-secret')->tsplImageDirectPrint($invalidDpiRequest);
assertSameValue(false, $invalidDpiResponse->status, 'invalid dpi status');
assertSameValue('dpi仅支持203或300', $invalidDpiResponse->message, 'invalid dpi message');

$invalidTemplateDpiRequest = new TsplTemplatePrintRequest();
$invalidTemplateDpiRequest->sn = 'TEST-SN';
$invalidTemplateDpiRequest->templateId = 1;
$invalidTemplateDpiRequest->dpi = 600;
$invalidTemplateDpiResponse = KuaimaiClient::createClient('test-app', 'test-secret')->tsplTemplatePrint($invalidTemplateDpiRequest);
assertSameValue(false, $invalidTemplateDpiResponse->status, 'invalid template dpi status');
assertSameValue('dpi仅支持203或300', $invalidTemplateDpiResponse->message, 'invalid template dpi message');

// 1. Missing templateData.width must fall back to 203dpi canvas width so 300dpi still scales by 1.5x.
$missingWidthTemplate = [
    'tagConfig' => json_encode(['width' => 10, 'height' => 10, 'printDirection' => 0], JSON_THROW_ON_ERROR),
    'templateData' => json_encode([
        'viewportTransform' => [1],
        'objects' => [[
            'type' => 'rect',
            'left' => 10,
            'top' => 10,
            'width' => 40,
            'height' => 40,
            'scaleX' => 1,
            'scaleY' => 1,
            'fill' => 'black',
        ]],
    ], JSON_THROW_ON_ERROR),
];
$missingW203 = nonWhiteBounds(TemplateRenderer::render($missingWidthTemplate, []));
$missingW300 = nonWhiteBounds(TemplateRenderer::render300Dpi($missingWidthTemplate, []));
assertSameValue(15, $missingW300['x'], 'missing templateData.width 300dpi x must scale by 1.5');
assertTrueValue(abs($missingW300['width'] - (int)round($missingW203['width'] * 1.5)) <= 1, 'missing templateData.width 300dpi rect width must scale by 1.5');
assertTrueValue(abs($missingW300['height'] - (int)round($missingW203['height'] * 1.5)) <= 1, 'missing templateData.width 300dpi rect height must scale by 1.5');

// 2. Ellipse strokeWidth must scale at 203/300dpi without overwriting interior pixels.
$ellipseTemplate = [
    'tagConfig' => json_encode(['width' => 20, 'height' => 20, 'printDirection' => 0], JSON_THROW_ON_ERROR),
    'templateData' => json_encode([
        'width' => 160,
        'viewportTransform' => [1],
        'objects' => [
            [
                'type' => 'rect',
                'left' => 65,
                'top' => 55,
                'width' => 10,
                'height' => 10,
                'scaleX' => 1,
                'scaleY' => 1,
                'fill' => 'black',
            ],
            [
                'type' => 'ellipse',
                'left' => 20,
                'top' => 20,
                'width' => 100,
                'height' => 80,
                'scaleX' => 1,
                'scaleY' => 1,
                'strokeWidth' => 4,
            ],
        ],
    ], JSON_THROW_ON_ERROR),
];
$measureTopStroke = static function (GdImage $img, int $cx): int {
    $run = 0;
    for ($y = 0; $y < intdiv(imagesy($img), 2); $y++) {
        if ((imagecolorat($img, $cx, $y) & 0xFFFFFF) !== 0xFFFFFF) {
            $run++;
        } elseif ($run > 0) {
            break;
        }
    }
    return $run;
};
$ellipse203 = TemplateRenderer::render($ellipseTemplate, []);
$ellipse300 = TemplateRenderer::render300Dpi($ellipseTemplate, []);
assertSameValue(4, $measureTopStroke($ellipse203, 70), '203dpi ellipse stroke thickness');
assertSameValue(6, $measureTopStroke($ellipse300, 105), '300dpi ellipse stroke thickness');
assertSameValue(0x000000, imagecolorat($ellipse300, 105, 90) & 0xFFFFFF, 'ellipse outline must preserve interior content');

// 3. Mocked KuaimaiClient end-to-end tests for 300dpi template response compatibility, pre-validation & batch errors.
$makeMockClient = static function (array $templateData, array $writeResponses): KuaimaiClient {
    return new class('test-app', 'test-secret', $templateData, $writeResponses) extends KuaimaiClient {
        /** @var TsplInstructRequest[] */
        public array $writtenRequests = [];
        private array $templateData;
        /** @var ResponseEnvelope[] */
        private array $writeResponses;

        public function __construct(string $appId, string $appSecret, array $templateData, array $writeResponses)
        {
            parent::__construct($appId, $appSecret);
            $this->templateData = $templateData;
            $this->writeResponses = $writeResponses;
        }

        public function getTemplate(int $templateId): ?ResponseEnvelope
        {
            $resp = new ResponseEnvelope();
            $resp->status = true;
            $resp->data = $this->templateData;
            return $resp;
        }

        public function tsplImageWrite(TsplInstructRequest $req): ResponseEnvelope
        {
            $idx = count($this->writtenRequests);
            $this->writtenRequests[] = $req;
            return $this->writeResponses[$idx] ?? ResponseEnvelope::fromArray([
                'status' => true,
                'code' => 100,
                'data' => 'JOB-' . ($idx + 1),
                'message' => 'ok',
            ]);
        }
    };
};

// 3a. Single-item 300dpi template print returns the raw ResponseEnvelope (compatible with 203dpi).
$singleClient = $makeMockClient(template(90, [$line]), [
    ResponseEnvelope::fromArray(['status' => true, 'code' => 100, 'data' => 'JOB-SINGLE', 'message' => 'ok']),
]);
$singleReq = new TsplTemplatePrintRequest();
$singleReq->sn = 'TEST-SN';
$singleReq->templateId = 1;
$singleReq->image = true;
$singleReq->dpi = 300;
$singleReq->renderDataArray = '[{}]';
$singleResp = $singleClient->tsplTemplatePrint($singleReq);
assertSameValue(true, $singleResp->status, '300dpi single status');
assertSameValue(100, $singleResp->code, '300dpi single code');
assertSameValue('JOB-SINGLE', $singleResp->data, '300dpi single data must match 203dpi shape');
assertSameValue('ok', $singleResp->message, '300dpi single message');
assertSameValue(1, count($singleClient->writtenRequests), '300dpi single write count');
$singleInstruct = base64_decode($singleClient->writtenRequests[0]->instructs ?? '', true);
assertTrueValue(is_string($singleInstruct) && str_starts_with($singleInstruct, "SIZE 20.0 mm, 10.0 mm\r\n"), '300dpi rotated 90deg must swap SIZE dimensions');

// 3b. Multi-item 300dpi template print succeeds and preserves code/message/data list.
$batchClient = $makeMockClient(template(0, [$line]), [
    ResponseEnvelope::fromArray(['status' => true, 'code' => 100, 'data' => 'JOB-1', 'message' => 'ok']),
    ResponseEnvelope::fromArray(['status' => true, 'code' => 100, 'data' => 'JOB-2', 'message' => 'ok']),
]);
$batchReq = new TsplTemplatePrintRequest();
$batchReq->sn = 'TEST-SN';
$batchReq->templateId = 1;
$batchReq->image = true;
$batchReq->dpi = 300;
$batchReq->renderDataArray = '[{},{}]';
$batchResp = $batchClient->tsplTemplatePrint($batchReq);
assertSameValue(true, $batchResp->status, '300dpi batch status');
assertSameValue(100, $batchResp->code, '300dpi batch code');
assertSameValue(2, count($batchResp->data), '300dpi batch response count');
assertSameValue('JOB-1', $batchResp->data[0]['data'], '300dpi batch first job');
assertSameValue('JOB-2', $batchResp->data[1]['data'], '300dpi batch second job');

// 3c. Multi-item 300dpi mid-batch write failure reports status=false and preserves prior sent results.
$midFailClient = $makeMockClient(template(0, [$line]), [
    ResponseEnvelope::fromArray(['status' => true, 'code' => 100, 'data' => 'JOB-1', 'message' => 'ok']),
    ResponseEnvelope::fromArray(['status' => false, 'code' => 500, 'data' => null, 'message' => 'device offline']),
]);
$midFailResp = $midFailClient->tsplTemplatePrint($batchReq);
assertSameValue(false, $midFailResp->status, '300dpi mid-batch failure status');
assertSameValue(500, $midFailResp->code, '300dpi mid-batch failure code');
assertSameValue('device offline', $midFailResp->message, '300dpi mid-batch failure message');
assertSameValue(2, count($midFailResp->data), '300dpi mid-batch failure must retain processed results');
assertSameValue('JOB-1', $midFailResp->data[0]['data'], '300dpi mid-batch must retain first jobId');

// 3d. Pre-render validation prevents partial dispatch if a later item fails rendering.
$preValidateTemplate = template(0, [[
    'type' => 'image',
    'componentType' => 'imagedata',
    'bindTable' => 't',
    'bindTableDataKey' => 'img',
    'left' => 0,
    'top' => 0,
    'scaleX' => 1,
    'scaleY' => 1,
]]);
$preValidateClient = $makeMockClient($preValidateTemplate, []);
$preValidateReq = new TsplTemplatePrintRequest();
$preValidateReq->sn = 'TEST-SN';
$preValidateReq->templateId = 1;
$preValidateReq->image = true;
$preValidateReq->dpi = 300;
// Enable strict mode so invalid image data in item 2 aborts rendering.
putenv('KUAIMAI_RENDER_STRICT=1');
try {
    $preValidateReq->renderDataArray = json_encode([
        ['t' => [['img' => '']]],
        ['t' => [['img' => '!!!not-valid-base64!!!']]],
    ], JSON_THROW_ON_ERROR);
    $preValidateResp = $preValidateClient->tsplTemplatePrint($preValidateReq);
    assertSameValue(false, $preValidateResp->status, 'pre-render failure status');
    assertSameValue(0, count($preValidateClient->writtenRequests), 'pre-render failure must not dispatch earlier items');
} finally {
    putenv('KUAIMAI_RENDER_STRICT');
}

// 4. 300dpi PDF conversion aligns with 12 dots/mm (304.8 DPI) and tsplPdfsPrint aggregates page failures.
$pdfTmp = sys_get_temp_dir() . '/kuaimai_dpi_pdf_' . bin2hex(random_bytes(4)) . '.pdf';
$wPt = 75 / 25.4 * 72;
$hPt = 100 / 25.4 * 72;
$stream = sprintf("0 0 0 rg 10 10 %.3f %.3f re f\n", $wPt - 20, $hPt - 20);
$objects = [
    1 => '<< /Type /Catalog /Pages 2 0 R >>',
    2 => '<< /Type /Pages /Count 2 /Kids [3 0 R 5 0 R] >>',
    3 => sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.6f %.6f] /Resources << >> /Contents 4 0 R >>', $wPt, $hPt),
    4 => '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
    5 => sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.6f %.6f] /Resources << >> /Contents 6 0 R >>', $wPt, $hPt),
    6 => '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream',
];
$pdfContent = "%PDF-1.4\n";
$offsets = [0];
foreach ($objects as $id => $obj) {
    $offsets[$id] = strlen($pdfContent);
    $pdfContent .= "$id 0 obj\n$obj\nendobj\n";
}
$xref = strlen($pdfContent);
$pdfContent .= "xref\n0 " . count($offsets) . "\n0000000000 65535 f \n";
foreach (array_slice($offsets, 1) as $offset) {
    $pdfContent .= sprintf("%010d 00000 n \n", $offset);
}
$pdfContent .= 'trailer << /Size ' . count($offsets) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
file_put_contents($pdfTmp, $pdfContent);

try {
    $pdfImages = PdfUtils::convertPdfsToImage($pdfTmp, 304.8, 1);
    assertSameValue(900, imagesx($pdfImages[0]), '75mm PDF at 304.8 DPI must rasterize directly to 900 dots');
    assertSameValue(1200, imagesy($pdfImages[0]), '100mm PDF at 304.8 DPI must rasterize directly to 1200 dots');

    // Auto-sized 300dpi PDF print should resolve exact 75x100mm SIZE without 1mm rounding loss.
    $autoPdfClient = $makeMockClient([], [
        ResponseEnvelope::fromArray(['status' => true, 'code' => 100, 'data' => 'PDF-AUTO-1', 'message' => 'ok']),
    ]);
    $autoPdfReq = new TsplPdfPrintRequest();
    $autoPdfReq->sn = 'TEST-SN';
    $autoPdfReq->filePath = $pdfTmp;
    $autoPdfReq->dpi = 300;
    $autoPdfReq->width = 0.0;
    $autoPdfReq->height = 0.0;
    $autoPdfResp = $autoPdfClient->tsplPdfPrint($autoPdfReq);
    assertSameValue(true, $autoPdfResp->status, 'auto-sized 300dpi pdf print status');
    $autoPdfInstruct = base64_decode($autoPdfClient->writtenRequests[0]->instructs ?? '', true);
    assertTrueValue(is_string($autoPdfInstruct) && str_starts_with($autoPdfInstruct, "SIZE 75.0 mm, 100.0 mm\r\nCLS\r\nBITMAP 0,0,113,"), '300dpi PDF must keep exact 75x100mm SIZE and 900-dot (113-byte) row width');

    $pdfClient = $makeMockClient([], [
        ResponseEnvelope::fromArray(['status' => true, 'code' => 100, 'data' => 'PDF-JOB-1', 'message' => 'ok']),
        ResponseEnvelope::fromArray(['status' => false, 'code' => 502, 'data' => null, 'message' => 'page 2 failed']),
    ]);
    $pdfReq = new TsplPdfPrintRequest();
    $pdfReq->sn = 'TEST-SN';
    $pdfReq->filePath = $pdfTmp;
    $pdfReq->dpi = 300;
    $pdfReq->width = 75.0;
    $pdfReq->height = 100.0;
    $pdfResp = $pdfClient->tsplPdfsPrint($pdfReq);
    assertSameValue(false, $pdfResp->status, 'tsplPdfsPrint must report status=false when any page fails');
    assertSameValue(502, $pdfResp->code, 'tsplPdfsPrint must surface first failure code');
    assertSameValue('page 2 failed', $pdfResp->message, 'tsplPdfsPrint must surface first failure message');
    assertSameValue(2, count($pdfResp->data), 'tsplPdfsPrint must retain all per-page results');
    assertSameValue('PDF-JOB-1', $pdfResp->data[0]['data'], 'tsplPdfsPrint must preserve page 1 jobId');
    assertSameValue(false, $pdfResp->data[1]['status'], 'tsplPdfsPrint must preserve page 2 failure');
} catch (\RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'Ghostscript')) {
        throw $e;
    }
} finally {
    @unlink($pdfTmp);
}

echo "DPI rendering tests passed\n";
