<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require dirname(__DIR__) . '/vendor/autoload.php';

use Kuaimai\Util\TemplateRenderer;

function assertFontCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function resetTemplateRendererFontState(array $fontDirs = [], array $fontIndex = []): void
{
    (new ReflectionProperty(TemplateRenderer::class, 'fontCache'))->setValue(null, []);
    (new ReflectionProperty(TemplateRenderer::class, 'boldFontCache'))->setValue(null, []);
    (new ReflectionProperty(TemplateRenderer::class, 'italicFontCache'))->setValue(null, []);
    (new ReflectionProperty(TemplateRenderer::class, 'fontDirs'))->setValue(null, $fontDirs);
    (new ReflectionProperty(TemplateRenderer::class, 'fontIndex'))->setValue(null, $fontIndex);
}

$bundledFont = dirname(__DIR__) . '/resources/fonts/wqy-microhei.ttc';
$bundledLicense = dirname(__DIR__) . '/resources/fonts/LICENSE_Apache2.txt';
assertFontCheck(is_file($bundledFont), 'Bundled wqy-microhei.ttc must exist');
assertFontCheck(is_file($bundledLicense), 'Bundled Apache 2.0 license must exist');

$findFont = new ReflectionMethod(TemplateRenderer::class, 'findFontPath');
$findFontForText = new ReflectionMethod(TemplateRenderer::class, 'findFontPathForText');

// 1. Clean Linux/Docker environment with NO system fonts: must resolve to bundled wqy-microhei.ttc and render CJK.
resetTemplateRendererFontState([dirname($bundledFont)], []);
foreach (['SimHei', '黑体', '微软雅黑', '宋体', 'UnknownCustomFont', null] as $family) {
    $resolved = $findFont->invoke(null, $family);
    assertFontCheck(
        $resolved !== null && realpath($resolved) === realpath($bundledFont),
        sprintf('Clean environment font %s must fall back to bundled wqy-microhei.ttc, got %s', var_export($family, true), var_export($resolved, true))
    );
}
$tpl = [
    'tagConfig' => json_encode(['width' => 60, 'height' => 40, 'printDirection' => 0], JSON_THROW_ON_ERROR),
    'templateData' => json_encode([
        'width' => '1449.0',
        'height' => '966.0',
        'viewportTransform' => [4.83, 0, 0, 4.83, 0, 0],
        'objects' => [[
            'type' => 'textbox',
            'left' => 8,
            'top' => 4,
            'width' => 260,
            'fontSize' => 12,
            'fontWeight' => 'bold',
            'fontFamily' => 'SimHei',
            'text' => '解螺旋AI一体机 制造商（上海）',
        ]],
    ], JSON_THROW_ON_ERROR),
];
$img = TemplateRenderer::render300Dpi($tpl, []);
$ink = 0;
for ($y = 0; $y < imagesy($img); $y++) {
    for ($x = 0; $x < imagesx($img); $x++) {
        if ((imagecolorat($img, $x, $y) & 0xFFFFFF) !== 0xFFFFFF) {
            $ink++;
        }
    }
}
assertFontCheck($ink > 1000, 'Bundled font must render Chinese glyphs cleanly at 300dpi');

// 2. When Arial.ttf and NotoSansCJK-Regular.ttc both exist, SimHei must pick NotoSansCJK, not Arial.
resetTemplateRendererFontState(['/nonexistent'], [
    'arial' => '/usr/share/fonts/truetype/msttcorefonts/Arial.ttf',
    'notosanscjk' => '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
]);
assertFontCheck(
    $findFont->invoke(null, 'SimHei') === '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc',
    'SimHei must prefer NotoSansCJK over Arial'
);

// 3. When DejaVuSans and common Linux/Windows CJK fonts coexist, SimHei must prefer CJK fonts over DejaVuSans.
foreach ([
    'notosanssc' => '/usr/share/fonts/noto/NotoSansSC-Regular.ttf',
    'sourcehansanscn' => '/usr/share/fonts/source/SourceHanSansCN-Regular.otf',
    'droidsansfallbackfull' => '/usr/share/fonts/droid/DroidSansFallbackFull.ttf',
    'msyh' => '/usr/share/fonts/custom/msyh.ttc',
    'simsun' => '/usr/share/fonts/custom/simsun.ttc',
    'uming' => '/usr/share/fonts/arphic/uming.ttc',
] as $key => $path) {
    resetTemplateRendererFontState(['/nonexistent'], [
        'dejavusans' => '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        $key => $path,
    ]);
    assertFontCheck(
        $findFont->invoke(null, 'SimHei') === $path,
        sprintf('SimHei must prefer %s over DejaVuSans', $key)
    );
}

// 4. Template explicitly specifying Latin-only "Arial" keeps Arial for ASCII, but switches to CJK font for Chinese text.
resetTemplateRendererFontState(['/nonexistent'], [
    'arial' => '/usr/share/fonts/truetype/Arial.ttf',
    'wqymicrohei' => $bundledFont,
]);
assertFontCheck(
    $findFontForText->invoke(null, 'Arial', 'HLX-A-1P-8') === '/usr/share/fonts/truetype/Arial.ttf',
    'ASCII text with Arial must keep Arial'
);
assertFontCheck(
    $findFontForText->invoke(null, 'Arial', '产品型号：HLX-A-1P-8') === $bundledFont,
    'Chinese text with Arial must fall back to CJK font'
);

// 5. KUAIMAI_FONT_DIRS must take precedence over system/bundled fonts and preserve Windows drive letters.
$customDir = sys_get_temp_dir() . '/kuaimai_font_dir_' . bin2hex(random_bytes(4));
mkdir($customDir, 0777, true);
$customFont = $customDir . '/wqy-microhei.ttc';
copy($bundledFont, $customFont);
$prevEnv = getenv('KUAIMAI_FONT_DIRS');
try {
    putenv('KUAIMAI_FONT_DIRS=' . $customDir . ';C:/FakeFontsDir');
    resetTemplateRendererFontState([], []);
    $dirs = (new ReflectionMethod(TemplateRenderer::class, 'getFontDirs'))->invoke(null);
    assertFontCheck($dirs[0] === $customDir, 'KUAIMAI_FONT_DIRS must be searched first');
    assertFontCheck(in_array('C:/FakeFontsDir', $dirs, true), 'Windows drive letter path in KUAIMAI_FONT_DIRS must not be split on drive colon');
    $index = (new ReflectionMethod(TemplateRenderer::class, 'getFontIndex'))->invoke(null);
    assertFontCheck(realpath($index['wqymicrohei']) === realpath($customFont), 'KUAIMAI_FONT_DIRS font must override bundled font');
} finally {
    putenv($prevEnv === false ? 'KUAIMAI_FONT_DIRS' : 'KUAIMAI_FONT_DIRS=' . $prevEnv);
    @unlink($customFont);
    @rmdir($customDir);
}

echo "Font resolution tests passed\n";
