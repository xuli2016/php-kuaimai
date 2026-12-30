<?php

namespace Kuaimai\Util;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Picqer\Barcode\BarcodeGeneratorPNG;

/**
 * TemplateRenderer
 * 对应 Java KuaimaiClient.tsplInstruct(replaceData, data, printTimes)
 */
class TemplateRenderer
{
    // -------------------------------------------------------------------------
    // 字体查找：按名称扫描系统字体目录
    // -------------------------------------------------------------------------

    /** @var array<string,string|null> */
    private static array $fontCache = [];
    /** @var array<string,string|null> */
    private static array $boldFontCache = [];
    /** @var array<string,string|null> */
    private static array $italicFontCache = [];

    private static array $fontDirs = [];
    /** @var array<string,string> */
    private static array $fontIndex = [];
    private static bool $missingFontLogged = false;

    private static function bundledFontDir(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'fonts';
    }

    private static function getFontDirs(): array
    {
        if (empty(self::$fontDirs)) {
            $home = getenv('HOME') ?: '';
            $extraRaw = (string)(getenv('KUAIMAI_FONT_DIRS') ?: '');
            // 保留 Windows 盘符（如 C:\fonts），同时兼容 Linux/macOS 的冒号与 Windows 的分号分隔。
            $extraDirs = $extraRaw !== '' ? (preg_split('/(?<![A-Za-z]):|;/', $extraRaw) ?: []) : [];
            self::$fontDirs = array_values(array_unique(array_filter(array_map('trim', [
                // 用户显式配置的字体目录优先级最高
                ...$extraDirs,
                '/System/Library/Fonts',
                '/System/Library/Fonts/Supplemental',
                '/Library/Fonts',
                $home ? $home . '/Library/Fonts' : '',
                '/usr/share/fonts',
                '/usr/local/share/fonts',
                $home ? $home . '/.local/share/fonts' : '',
                $home ? $home . '/.fonts' : '',
                'C:/Windows/Fonts',
                // SDK 内置开源中文字体目录作为兜底，免除环境字体配置并兼容 open_basedir
                self::bundledFontDir(),
            ]))));
        }
        return self::$fontDirs;
    }

    private static function normalizeFontKey(string $value): string
    {
        $value = trim($value, " \t\n\r\0\x0B\"'");
        $value = preg_replace('/\.(ttf|ttc|otf|otc)$/i', '', $value) ?? $value;
        $value = preg_replace('/\b(regular|normal|book|roman)\b/i', '', $value) ?? $value;
        $value = preg_replace('/[\s\-_]+/u', '', $value) ?? $value;
        return mb_strtolower($value);
    }

    /**
     * Build a one-time font index from system font directories.
     * We index recursively because Linux distributions often store fonts in nested directories.
     *
     * @return array<string,string>
     */
    private static function getFontIndex(): array
    {
        if (!empty(self::$fontIndex)) {
            return self::$fontIndex;
        }

        $index = [];
        foreach (self::getFontDirs() as $dir) {
            if (!@is_dir($dir)) {
                continue;
            }

            try {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
                );
            } catch (\Throwable) {
                continue;
            }

            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }

                $extension = strtolower($file->getExtension());
                if (!in_array($extension, ['ttf', 'ttc', 'otf', 'otc'], true)) {
                    continue;
                }

                $path = $file->getPathname();
                $base = $file->getBasename();
                $stem = pathinfo($base, PATHINFO_FILENAME);
                foreach ([$base, $stem] as $name) {
                    $normalized = self::normalizeFontKey($name);
                    if ($normalized !== '' && !isset($index[$normalized])) {
                        $index[$normalized] = $path;
                    }
                }
            }
        }

        self::$fontIndex = $index;
        return self::$fontIndex;
    }

    /**
     * Templates may store CSS-like font stacks such as "'PingFang SC', 'Microsoft YaHei', sans-serif".
     *
     * @return string[]
     */
    private static function splitFontFamilies(?string $fontFamily): array
    {
        if ($fontFamily === null) {
            return [];
        }

        $parts = preg_split('/\s*,\s*/', $fontFamily) ?: [];
        $families = [];
        foreach ($parts as $part) {
            $part = trim($part, " \t\n\r\0\x0B\"'");
            if ($part !== '') {
                $families[] = $part;
            }
        }
        return $families;
    }

    /**
     * 通过字体名称查找 TTF/TTC 文件路径。
     * 策略：先精确匹配文件名（去空格、不区分大小写），再 fallback 到苹方/宋体/黑体。
     */
    private static function findFontPath(?string $fontFamily): ?string
    {
        if (!$fontFamily) return self::defaultFont();

        $key = $fontFamily;
        if (array_key_exists($key, self::$fontCache)) {
            return self::$fontCache[$key];
        }

        $families = self::splitFontFamilies($fontFamily);
        if (empty($families)) {
            $families = [$fontFamily];
        }

        $fontIndex = self::getFontIndex();
        foreach ($families as $family) {
            if (@is_file($family)) {
                return self::$fontCache[$key] = $family;
            }

            foreach (self::buildCandidates($family) as $candidate) {
                $normalized = self::normalizeFontKey($candidate);
                if ($normalized !== '' && isset($fontIndex[$normalized])) {
                    return self::$fontCache[$key] = $fontIndex[$normalized];
                }
            }
        }

        // 未找到 → fallback
        return self::$fontCache[$key] = self::defaultFont();
    }

    /**
     * 根据字体名生成候选文件名列表（覆盖中英文字体常见命名）
     */
    private static function buildCandidates(string $name): array
    {
        $n = trim($name, " \t\n\r\0\x0B\"'");
        // 中文字体名映射
        $zhMap = [
            '楷体'     => ['SIMKAI.TTF', 'STKaiti.ttf', 'KaiTi.ttf', 'simkai.ttf', 'Songti.ttc', 'PingFang.ttc'],
            '仿宋'     => ['STFangsong.ttf', 'FangSong.ttf', 'simfang.ttf', 'Songti.ttc', 'PingFang.ttc'],
            '宋体'     => ['SIMSUN.TTC', 'simsun.ttc', 'Songti.ttc', 'STSong.ttf', 'PingFang.ttc', 'wqy-zenhei.ttc', 'wqy-microhei.ttc'],
            // Java AWT on macOS does not resolve the localized name "黑体" as SimHei here;
            // it falls back through Dialog/CoreText. These candidates are closer than STHeiti Light.
            '黑体'     => ['Arial Unicode.ttf', 'STHeiti Medium.ttc', 'SIMHEI.TTF', 'simhei.ttf', 'STHeiti Light.ttc', 'PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            '微软雅黑' => ['Microsoft Yahei-1.ttf', 'msyh.ttc', 'PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            '苹方'     => ['PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            '华文楷体' => ['SIMKAI.TTF', 'STKaiti.ttf', 'Songti.ttc', 'PingFang.ttc'],
            '华文宋体' => ['SIMSUN.TTC', 'simsun.ttc', 'STSong.ttf', 'Songti.ttc', 'PingFang.ttc', 'wqy-zenhei.ttc', 'wqy-microhei.ttc'],
            '华文黑体' => ['STHeiti Medium.ttc', 'STHeiti Light.ttc', 'SIMHEI.TTF', 'simhei.ttf', 'PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
        ];
        // English name aliases (case-insensitive key)
        $zhMapEn = [
            'kaiti'         => ['SIMKAI.TTF', 'STKaiti.ttf', 'KaiTi.ttf', 'simkai.ttf', 'Songti.ttc', 'PingFang.ttc'],
            'simkai'        => ['SIMKAI.TTF', 'STKaiti.ttf'],
            'stsong'        => ['STSong.ttf', 'Songti.ttc'],
            'simsun'        => ['SIMSUN.TTC', 'simsun.ttc', 'Songti.ttc', 'wqy-zenhei.ttc', 'wqy-microhei.ttc'],
            'nsimson'       => ['SIMSUN.TTC', 'simsun.ttc', 'Songti.ttc', 'PingFang.ttc', 'wqy-zenhei.ttc', 'wqy-microhei.ttc'],
            'nsimsum'       => ['SIMSUN.TTC', 'simsun.ttc', 'Songti.ttc', 'PingFang.ttc', 'wqy-zenhei.ttc', 'wqy-microhei.ttc'],
            'nsimsun'       => ['SIMSUN.TTC', 'simsun.ttc', 'Songti.ttc', 'PingFang.ttc', 'wqy-zenhei.ttc', 'wqy-microhei.ttc'],
            'simhei'        => ['SIMHEI.TTF', 'simhei.ttf', 'STHeiti Medium.ttc', 'STHeiti Light.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc', 'NotoSansCJK-Regular.ttc', 'NotoSansSC-Regular.ttf', 'SourceHanSansCN-Regular.otf'],
            'dialog'        => ['Arial Unicode.ttf', 'STHeiti Medium.ttc', 'SIMSUN.TTC', 'PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            'microsoftyahei'=> ['Microsoft Yahei-1.ttf', 'msyh.ttc', 'PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            'microsoft yahei' => ['Microsoft Yahei-1.ttf', 'msyh.ttc', 'PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            'pingfang'      => ['PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            'pingfangsc'    => ['PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            'pingfang sc'   => ['PingFang.ttc', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            'heiti sc'      => ['STHeiti Light.ttc', 'PingFang.ttc', 'simhei.ttf', 'wqy-microhei.ttc', 'wqy-zenhei.ttc'],
            'songti sc'     => ['Songti.ttc', 'STSong.ttf', 'wqy-zenhei.ttc', 'wqy-microhei.ttc'],
        ];

        if (isset($zhMap[$n])) {
            return array_values(array_unique(array_merge($zhMap[$n], self::defaultCandidates())));
        }
        $nLower = mb_strtolower($n);
        if (isset($zhMapEn[$nLower])) {
            return array_values(array_unique(array_merge($zhMapEn[$nLower], self::defaultCandidates())));
        }

        // 英文：尝试 "Name.ttf", "Name Bold.ttf", "Name.ttc" 等
        return array_unique(array_merge([
            $n,
            $n . '.ttf',
            $n . '.ttc',
            $n . '.otf',
            $n . '.otc',
            str_replace(' ', '', $n) . '.ttf',
            str_replace(' ', '', $n) . '.ttc',
            str_replace(' ', '', $n) . '.otf',
            str_replace(' ', '', $n) . '.otc',
            $n . ' Regular.ttf',
        ], self::defaultCandidates()));
    }

    private static function defaultCjkCandidates(): array
    {
        return [
            'PingFang.ttc',
            'SIMHEI.TTF',
            'simhei.ttf',
            'STHeiti Medium.ttc',
            'STHeiti Light.ttc',
            'Microsoft Yahei-1.ttf',
            'msyh.ttc',
            'msyh.ttf',
            'wqy-microhei.ttc',
            'wqy-microhei.ttf',
            'wqy-zenhei.ttc',
            'wqy-zenhei.ttf',
            'NotoSansCJK-Regular.ttc',
            'NotoSansCJK-Regular.otf',
            'NotoSansCJKsc-Regular.otf',
            'NotoSansCJKsc-Regular.ttf',
            'NotoSansSC-Regular.ttf',
            'NotoSansSC-Regular.otf',
            'NotoSansCJK-Medium.ttc',
            'SourceHanSansCN-Regular.otf',
            'SourceHanSansCN-Normal.otf',
            'SourceHanSansSC-Regular.otf',
            'DroidSansFallbackFull.ttf',
            'DroidSansFallback.ttf',
            'SIMSUN.TTC',
            'simsun.ttc',
            'Songti.ttc',
            'STSong.ttf',
            'uming.ttc',
            'ukai.ttc',
            'Arial Unicode.ttf',
        ];
    }

    private static function defaultLatinCandidates(): array
    {
        return [
            'Arial.ttf',
            'Helvetica.ttc',
            'Helvetica.ttf',
            'DejaVuSans.ttf',
        ];
    }

    private static function defaultCandidates(): array
    {
        // 所有中文字体候选优先于纯西文字体，避免已安装或内置 CJK 字体时仍被 Arial/DejaVuSans 截胡。
        return array_merge(self::defaultCjkCandidates(), self::defaultLatinCandidates());
    }

    private static function defaultFont(): ?string
    {
        $fontIndex = self::getFontIndex();
        foreach (self::defaultCandidates() as $candidate) {
            $normalized = self::normalizeFontKey($candidate);
            if ($normalized !== '' && isset($fontIndex[$normalized])) {
                return $fontIndex[$normalized];
            }
        }
        return self::bundledFallbackFont();
    }

    private static function defaultCjkFont(): ?string
    {
        $fontIndex = self::getFontIndex();
        foreach (self::defaultCjkCandidates() as $candidate) {
            $normalized = self::normalizeFontKey($candidate);
            if ($normalized !== '' && isset($fontIndex[$normalized])) {
                return $fontIndex[$normalized];
            }
        }
        return self::bundledFallbackFont();
    }

    private static function bundledFallbackFont(): ?string
    {
        $bundled = self::bundledFontDir() . DIRECTORY_SEPARATOR . 'wqy-microhei.ttc';
        return @is_file($bundled) ? $bundled : null;
    }

    private static function containsCjk(string $text): bool
    {
        return preg_match('/[\x{2E80}-\x{9FFF}\x{F900}-\x{FAFF}\x{FE30}-\x{FE4F}\x{FF00}-\x{FFEF}]/u', $text) === 1;
    }

    private static function isLatinOnlyFont(?string $fontPath): bool
    {
        if ($fontPath === null) {
            return false;
        }
        $key = self::normalizeFontKey(pathinfo($fontPath, PATHINFO_FILENAME));
        if (str_contains($key, 'unicode') || str_contains($key, 'cjk') || str_contains($key, 'fallback')) {
            return false;
        }
        return (bool)preg_match(
            '/^(?:arial|helvetica|dejavusans|dejavuserif|dejavusansmono|times|timesnewroman|courier|couriernew|verdana|tahoma|georgia|trebuchet|calibri|cambria|consola|segoeui|liberation|freesans|freeserif|freemono|ubuntu|roboto|opensans)/i',
            $key
        );
    }

    private static function findFontPathForText(?string $fontFamily, string $content): ?string
    {
        $fontPath = self::findFontPath($fontFamily);
        if ($fontPath !== null && self::containsCjk($content) && self::isLatinOnlyFont($fontPath)) {
            return self::defaultCjkFont() ?? $fontPath;
        }
        return $fontPath;
    }

    /** Find a bold face of the resolved font; null means synthetic bold is needed. */
    private static function findBoldFontPath(?string $fontPath): ?string
    {
        if ($fontPath === null) {
            return null;
        }
        if (array_key_exists($fontPath, self::$boldFontCache)) {
            return self::$boldFontCache[$fontPath];
        }

        $stem = pathinfo($fontPath, PATHINFO_FILENAME);
        $key = self::normalizeFontKey($stem);
        // Avoid applying synthetic bold again when an explicit bold font is supplied.
        if (preg_match('/(?:bold(?:italic|oblique)?|bd)$/i', $key)
            || in_array($key, ['arialbi', 'timesbi', 'courbi', 'verdanab', 'verdanaz',
                'calibrib', 'calibriz', 'cambriab', 'cambriaz', 'consolab', 'consolaz', 'segoeuib', 'segoeuiz'], true)) {
            return self::$boldFontCache[$fontPath] = $fontPath;
        }

        $base = preg_replace('/[\s_-]*(?:regular|normal|book|roman)$/i', '', $stem) ?? $stem;
        $names = [$base . ' Bold', $base . '-Bold', $base . 'Bold', $base . 'bd', $base . 'b'];
        $extensions = array_unique([pathinfo($fontPath, PATHINFO_EXTENSION), 'ttf', 'ttc', 'otf', 'otc']);
        $fontIndex = self::getFontIndex();
        foreach ($names as $name) {
            // Explicit font paths may live outside the configured font directories.
            foreach ($extensions as $extension) {
                $candidate = dirname($fontPath) . DIRECTORY_SEPARATOR . $name . '.' . $extension;
                if (is_file($candidate)) {
                    return self::$boldFontCache[$fontPath] = $candidate;
                }
            }
            $normalized = self::normalizeFontKey($name);
            if (isset($fontIndex[$normalized])) {
                return self::$boldFontCache[$fontPath] = $fontIndex[$normalized];
            }
        }

        return self::$boldFontCache[$fontPath] = null;
    }

    private static function isBoldFontWeight(mixed $fontWeight): bool
    {
        $weight = strtolower(trim((string)$fontWeight));
        return in_array($weight, ['bold', 'bolder'], true)
            || (is_numeric($weight) && (float)$weight >= 600);
    }

    /** Keep the resolved family/weight when selecting an italic face. */
    private static function findItalicFontPath(?string $fontPath): ?string
    {
        if ($fontPath === null) {
            return null;
        }
        if (array_key_exists($fontPath, self::$italicFontCache)) {
            return self::$italicFontCache[$fontPath];
        }
        $stem = pathinfo($fontPath, PATHINFO_FILENAME);
        $key = self::normalizeFontKey($stem);
        if (preg_match('/(?:italic|oblique)$/i', $key)
            || in_array($key, ['ariali', 'arialbi', 'timesi', 'timesbi', 'couri', 'courbi',
                'verdanai', 'verdanaz', 'calibrii', 'calibriz', 'cambriai', 'cambriaz',
                'consolai', 'consolaz', 'segoeuii', 'segoeuiz'], true)) {
            return self::$italicFontCache[$fontPath] = $fontPath;
        }

        $base = preg_replace('/[\s_-]*(?:regular|normal|book|roman)$/i', '', $stem) ?? $stem;
        $boldBase = preg_replace('/[\s_-]*bold$/i', '', $base) ?? $base;
        $names = [$base . ' Italic', $base . '-Italic', $base . 'Italic',
            $base . ' Oblique', $base . '-Oblique', $base . 'Oblique'];
        if ($boldBase !== $base) {
            $names = array_merge($names, [$boldBase . ' Bold Italic', $boldBase . '-BoldItalic',
                $boldBase . 'BoldItalic', $boldBase . ' Bold Oblique', $boldBase . '-BoldOblique']);
        }
        $windowsAliases = [
            'arial' => 'ariali', 'arialbd' => 'arialbi', 'times' => 'timesi', 'timesbd' => 'timesbi',
            'cour' => 'couri', 'courbd' => 'courbi', 'verdana' => 'verdanai', 'verdanab' => 'verdanaz',
            'calibri' => 'calibrii', 'calibrib' => 'calibriz', 'cambria' => 'cambriai', 'cambriab' => 'cambriaz',
            'consola' => 'consolai', 'consolab' => 'consolaz', 'segoeui' => 'segoeuii', 'segoeuib' => 'segoeuiz',
        ];
        if (isset($windowsAliases[$key])) {
            $names[] = $windowsAliases[$key];
        }
        $extensions = array_unique([pathinfo($fontPath, PATHINFO_EXTENSION), 'ttf', 'ttc', 'otf', 'otc']);
        $fontIndex = self::getFontIndex();
        foreach ($names as $name) {
            foreach ($extensions as $extension) {
                $candidate = dirname($fontPath) . DIRECTORY_SEPARATOR . $name . '.' . $extension;
                if (is_file($candidate)) {
                    return self::$italicFontCache[$fontPath] = $candidate;
                }
            }
            $normalized = self::normalizeFontKey($name);
            if (isset($fontIndex[$normalized])) {
                return self::$italicFontCache[$fontPath] = $fontIndex[$normalized];
            }
        }
        return self::$italicFontCache[$fontPath] = null;
    }

    private static function logRenderError(string $stage, \Throwable $e, array $meta = []): void
    {
        $json = $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '{}';
        if ($json === false) {
            $json = '{}';
        }
        error_log(sprintf(
            '[Kuaimai TemplateRenderer][%s] %s (%s) meta=%s',
            $stage,
            $e->getMessage(),
            $e::class,
            $json
        ));
    }

    private static function isCriticalObject(array $obj): bool
    {
        return in_array($obj['componentType'] ?? '', ['barcode', 'qrcode'], true);
    }

    private static function handleObjectRenderError(array $obj, \Throwable $e): void
    {
        $meta = [
            'type' => $obj['type'] ?? '',
            'componentType' => $obj['componentType'] ?? '',
            'text' => $obj['text'] ?? '',
            'bindTable' => $obj['bindTable'] ?? '',
            'bindTableDataKey' => $obj['bindTableDataKey'] ?? '',
        ];
        self::logRenderError('object', $e, $meta);

        if (self::isCriticalObject($obj) || getenv('KUAIMAI_RENDER_STRICT')) {
            throw new \RuntimeException('模板元素渲染失败: ' . ($obj['componentType'] ?? $obj['type'] ?? 'unknown'), 0, $e);
        }
    }

    // -------------------------------------------------------------------------
    // 渲染数据提取 (对应 Java TsplImageUtil.getContent)
    // -------------------------------------------------------------------------

    private static function getContent(array $obj, array $renderData): string
    {
        $text      = (string)($obj['text'] ?? '');
        $bindTable = $obj['bindTable'] ?? null;
        $bindKey   = $obj['bindTableDataKey'] ?? null;

        if ($bindTable && isset($renderData[$bindTable])) {
            $arr = $renderData[$bindTable];
            $row = is_array($arr) ? ($arr[0] ?? null) : null;
            if (is_array($row) && $bindKey !== null && isset($row[$bindKey])) {
                $text = (string)$row[$bindKey];
            }
        }
        return $text;
    }

    // -------------------------------------------------------------------------
    // 文字绘制 (对应 Java TsplImageUtil.writeText / drawSingleText)
    // -------------------------------------------------------------------------

    private static function drawText(
        \GdImage $img,
        array $obj,
        array $renderData,
        float $rate,
        float $dotScale = 1.0
    ): void
    {
        $scaleX   = (float)($obj['scaleX'] ?? 1);
        $width    = (float)($obj['width']  ?? 24) * $rate * $scaleX;
        $fontSize = (int)max(round(8 * $dotScale), round((float)($obj['fontSize'] ?? 12) * $rate * $scaleX));
        $drawFontSize = max(1, (int)round($fontSize * 0.75));
        $left     = (float)($obj['left']   ?? 0) * $rate;
        $top      = (float)($obj['top']    ?? 0) * $rate;
        $angle    = (float)($obj['angle']  ?? 0);

        $fontWeight   = $obj['fontWeight']  ?? '';
        $fontStyle    = $obj['fontStyle']   ?? '';
        $fontFamily   = $obj['fontFamily']  ?? null;
        $textAlign    = $obj['textAlign']   ?? 'left';
        $maxRows      = isset($obj['kmTextboxMaxRows']) ? (int)$obj['kmTextboxMaxRows'] : 0;
        $reverse      = in_array(strtolower(trim((string)($obj['backgroundColor'] ?? ''))), ['#000', '#000000'], true);
        $isItalic     = in_array(strtolower(trim((string)$fontStyle)), ['italic', 'oblique'], true);
        $underline    = (bool)($obj['underline'] ?? false);
        $lineThrough  = (bool)($obj['linethrough'] ?? false);

        $content  = self::getContent($obj, $renderData);
        $fontPath = self::findFontPathForText($fontFamily, $content);
        $isBold = self::isBoldFontWeight($fontWeight);
        $boldFontPath = $isBold ? self::findBoldFontPath($fontPath) : null;
        $fontPath = $boldFontPath ?? $fontPath;
        $italicFontPath = $isItalic ? self::findItalicFontPath($fontPath) : null;
        $fontPath = $italicFontPath ?? $fontPath;
        // Java Font.ITALIC also slants fonts without an italic face (common for CJK).
        $italicShear = $isItalic && $italicFontPath === null ? 0.2 : 0.0;
        // GD has no font-weight parameter. Thicken fonts without a bold face along
        // the text baseline, scaling the extra dots with the rendered font size.
        $boldOffset = $isBold && $boldFontPath === null ? max(1, (int)round($fontSize / 24)) : 0;
        $black    = imagecolorallocate($img, 0, 0, 0);

        // 换行
        $wrapWidth = (int)$width;
        if ($wrapWidth > 0) {
            $wrapWidth = max(1, $wrapWidth - $boldOffset);
        }
        $lines = self::wrapLines($content, $fontPath, $drawFontSize, $wrapWidth, $italicShear);
        if ($maxRows > 0) {
            $lines = array_slice($lines, 0, $maxRows);
        }

        $y = (int)$top;
        foreach ($lines as $line) {
            $y += $fontSize;

            $hasFont = $fontPath && file_exists($fontPath);
            if ($hasFont) {
                $bbox  = imagettfbbox($drawFontSize, 0, $fontPath, $line);
                $textW = abs($bbox[4] - $bbox[0]) + $boldOffset
                    + (int)ceil((max($bbox[1], $bbox[3], $bbox[5], $bbox[7]) - min($bbox[1], $bbox[3], $bbox[5], $bbox[7])) * $italicShear);
                $x = match ($textAlign) {
                    'center' => (int)($left + ($width - $textW) / 2),
                    'right'  => (int)($left + $width - $textW),
                    default  => (int)$left,
                };
            } else {
                $textW = imagefontwidth(5) * strlen($line) + $boldOffset;
                $x = (int)$left;
            }
            if ($isItalic || $underline || $lineThrough || $reverse) {
                self::drawStyledTextLine($img, $hasFont ? $fontPath : null, $line, $drawFontSize,
                    $fontSize, $x, $y, $textW, $angle, $boldOffset, $italicShear,
                    $underline, $lineThrough, $reverse, $dotScale);
            } elseif ($hasFont) {
                self::drawTextLine($img, $drawFontSize, $angle, $x, $y, $black, $fontPath, $line, $boldOffset);
            } else {
                // GD 内置字体 fallback（仅支持 ISO-8859-1，含中文时记录告警）
                if (!self::$missingFontLogged && preg_match('/[^\x00-\x7F]/', $line) === 1) {
                    self::$missingFontLogged = true;
                    error_log('[Kuaimai TemplateRenderer][font] 未找到可用中文字体，GD 内置字体不支持中文可能导致乱码，请检查 resources/fonts/wqy-microhei.ttc 或配置 KUAIMAI_FONT_DIRS');
                }
                for ($offset = 0; $offset <= $boldOffset; $offset++) {
                    imagestring($img, 5, (int)$left + $offset, $y - $fontSize, $line, $black);
                }
            }
            $y += (int)round(8 * $dotScale);  // 203dpi +8 dot，300dpi +12 dot
        }
    }

    private static function drawTextLine(
        \GdImage $img,
        int $fontSize,
        float $angle,
        int $x,
        int $y,
        int $color,
        string $fontPath,
        string $line,
        int $boldOffset
    ): void {
        $radians = deg2rad($angle);
        for ($offset = 0; $offset <= $boldOffset; $offset++) {
            imagettftext(
                $img,
                $fontSize,
                $angle,
                $x + (int)round($offset * cos($radians)),
                $y - (int)round($offset * sin($radians)),
                $color,
                $fontPath,
                $line
            );
        }
    }

    /**
     * Draw styles on one local layer, then rotate text, decorations and reverse
     * background together, as Java MultilingualTextLayout.draw() does.
     */
    private static function drawStyledTextLine(
        \GdImage $img,
        ?string $fontPath,
        string $line,
        int $drawFontSize,
        int $fontSize,
        int $x,
        int $y,
        int $textWidth,
        float $angle,
        int $boldOffset,
        float $italicShear,
        bool $underline,
        bool $lineThrough,
        bool $reverse,
        float $dotScale
    ): void {
        // Java's empty TextLayout does not draw a background or decoration.
        if ($line === '') {
            return;
        }
        $bbox = $fontPath ? imagettfbbox($drawFontSize, 0, $fontPath, $line)
            : [0, 0, $textWidth, 0, $textWidth, -$fontSize, 0, -$fontSize];
        $thickness = max(1, (int)round($fontSize / 24));
        $underlineY = max(1, (int)round($fontSize * 0.08));
        $padding = max(1, (int)round($dotScale));
        $bottom = max((int)round(4 * $dotScale), max($bbox[1], $bbox[3], $bbox[5], $bbox[7]));
        if ($underline) {
            $bottom = max($bottom, $underlineY + $thickness);
        }
        $top = min(-$fontSize, min($bbox[1], $bbox[3], $bbox[5], $bbox[7]));
        $left = min(0, min($bbox[0], $bbox[2], $bbox[4], $bbox[6])) - (int)ceil($bottom * $italicShear) - $padding;
        $right = max($textWidth, max($bbox[0], $bbox[2], $bbox[4], $bbox[6]) + $boldOffset + (int)ceil(-$top * $italicShear)) + $padding;
        $top -= $padding;
        $bottom += $padding;
        $width = max(1, $right - $left + 1);
        $height = max(1, $bottom - $top + 1);
        $baselineX = -$left;
        $baselineY = -$top;

        $glyphs = self::transparentTextLayer($width, $height);
        $ink = $reverse ? imagecolorallocate($glyphs, 255, 255, 255) : imagecolorallocate($glyphs, 0, 0, 0);
        if ($fontPath) {
            self::drawTextLine($glyphs, $drawFontSize, 0, $baselineX, $baselineY, $ink, $fontPath, $line, $boldOffset);
        } else {
            for ($offset = 0; $offset <= $boldOffset; $offset++) {
                imagestring($glyphs, 5, $baselineX + $offset, $baselineY - $fontSize, $line, $ink);
            }
        }
        $layer = self::transparentTextLayer($width, $height);
        if ($reverse) {
            imagefilledrectangle($layer, 0, 0, $width - 1, $height - 1, imagecolorallocate($layer, 0, 0, 0));
        }
        if ($italicShear > 0) {
            for ($row = 0; $row < $height; $row++) {
                $offset = (int)round(($baselineY - $row) * $italicShear);
                imagecopy($layer, $glyphs, $offset, $row, 0, $row, $width, 1);
            }
        } else {
            imagecopy($layer, $glyphs, 0, 0, 0, 0, $width, $height);
        }
        $decorationColor = $reverse ? imagecolorallocate($layer, 255, 255, 255) : imagecolorallocate($layer, 0, 0, 0);
        foreach ([$underline ? $underlineY : null, $lineThrough ? -(int)round($fontSize * 0.3) : null] as $offset) {
            if ($offset !== null && $textWidth > 0) {
                imagefilledrectangle($layer, $baselineX, $baselineY + $offset,
                    $baselineX + $textWidth - 1, $baselineY + $offset + $thickness - 1, $decorationColor);
            }
        }

        if (fmod($angle, 360.0) !== 0.0) {
            $transparent = imagecolorallocatealpha($layer, 255, 255, 255, 127);
            $rotated = imagerotate($layer, $angle, $transparent);
            if ($rotated === false) {
                throw new \RuntimeException('文字样式旋转失败');
            }
            $radians = deg2rad($angle);
            $dx = $baselineX - ($width - 1) / 2;
            $dy = $baselineY - ($height - 1) / 2;
            $baselineX = (int)round((imagesx($rotated) - 1) / 2 + $dx * cos($radians) + $dy * sin($radians));
            $baselineY = (int)round((imagesy($rotated) - 1) / 2 - $dx * sin($radians) + $dy * cos($radians));
            $layer = $rotated;
        }
        imagecopy($img, $layer, $x - $baselineX, $y - $baselineY, 0, 0, imagesx($layer), imagesy($layer));
    }

    private static function transparentTextLayer(int $width, int $height): \GdImage
    {
        $layer = imagecreatetruecolor($width, $height);
        imagealphablending($layer, false);
        imagefill($layer, 0, 0, imagecolorallocatealpha($layer, 255, 255, 255, 127));
        imagesavealpha($layer, true);
        imagealphablending($layer, true);
        return $layer;
    }

    private static function wrapLines(string $text, ?string $fontPath, int $fontSize, int $maxWidth, float $italicShear = 0.0): array
    {
        if (!$text) return [''];
        if (!$fontPath || !file_exists($fontPath) || $maxWidth <= 0) return [$text];

        $lines = [];
        foreach (explode("\n", $text) as $para) {
            $cur = '';
            foreach (mb_str_split($para, 1, 'UTF-8') as $ch) {
                $test = $cur . $ch;
                $bbox = imagettfbbox($fontSize, 0, $fontPath, $test);
                $textWidth = abs($bbox[4] - $bbox[0])
                    + (int)ceil((max($bbox[1], $bbox[3], $bbox[5], $bbox[7]) - min($bbox[1], $bbox[3], $bbox[5], $bbox[7])) * $italicShear);
                if ($cur !== '' && $textWidth > $maxWidth) {
                    $lines[] = $cur;
                    $cur     = $ch;
                } else {
                    $cur = $test;
                }
            }
            $lines[] = $cur;
        }
        return $lines ?: [''];
    }

    // -------------------------------------------------------------------------
    // 条码 / 二维码 (对应 Java TsplImageUtil.writeCode)
    // -------------------------------------------------------------------------

    private static function drawCode(
        \GdImage $canvas,
        array $obj,
        array $renderData,
        float $rate,
        float $dotScale = 1.0
    ): void
    {
        $content = self::getContent($obj, $renderData);
        if (!$content) return;

        $scaleX = (float)($obj['scaleX'] ?? 1);
        $scaleY = (float)($obj['scaleY'] ?? 1);
        $left   = (int)((float)($obj['left']   ?? 0) * $rate);
        $top    = (int)((float)($obj['top']    ?? 0) * $rate);
        $width  = (int)((float)($obj['width']  ?? 50) * $scaleX * $rate);
        $height = (int)((float)($obj['height'] ?? 30) * $scaleY * $rate);

        $componentType = $obj['componentType'] ?? '';

        if ($componentType === 'qrcode') {
            self::pasteQRCode($canvas, $content, $left, $top, $width, $height);
        } else {
            self::pasteBarcode($canvas, $obj, $content, $left, $top, $width, $height, $rate, $dotScale);
        }
    }

    private static function pasteQRCode(\GdImage $canvas, string $content, int $x, int $y, int $w, int $h): void
    {
        if ($w <= 0 || $h <= 0) {
            return;
        }

        $options = new QROptions([
            'outputType'       => \chillerlan\QRCode\Output\QROutputInterface::GDIMAGE_PNG,
            'outputBase64'     => true,
            'imageTransparent' => false,
            'eccLevel'         => \chillerlan\QRCode\QRCode::ECC_M,
            'scale'            => 1,
            'addQuietzone'     => false,
            'quietzoneSize'    => 0,
        ]);
        $b64 = (new QRCode($options))->render($content);
        $commaPos = strpos($b64, ',');
        if ($commaPos === false) {
            throw new \RuntimeException('二维码输出不是 data URI');
        }

        $png = base64_decode(substr($b64, $commaPos + 1), true);
        if ($png === false) {
            throw new \RuntimeException('二维码图片 Base64 解码失败');
        }

        $qrImg = imagecreatefromstring($png);
        if (!$qrImg) {
            throw new \RuntimeException('二维码 PNG 解析失败');
        }

        $resized = imagecreatetruecolor($w, $h);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        $transparent = imagecolorallocatealpha($resized, 255, 255, 255, 127);
        imagefill($resized, 0, 0, $transparent);
        imagealphablending($resized, true);

        $srcW = imagesx($qrImg);
        $srcH = imagesy($qrImg);
        $moduleSize = (int)floor(min($w / $srcW, $h / $srcH));
        if ($moduleSize >= 1) {
            $targetW = $srcW * $moduleSize;
            $targetH = $srcH * $moduleSize;
            $dstX = (int)round(($w - $targetW) / 2);
            $dstY = (int)round(($h - $targetH) / 2);
        } else {
            $targetW = $w;
            $targetH = $h;
            $dstX = 0;
            $dstY = 0;
        }

        // Match Java/ZXing behavior: keep modules on whole pixels and center leftovers.
        imagecopyresized($resized, $qrImg, $dstX, $dstY, 0, 0, $targetW, $targetH, $srcW, $srcH);
        imagealphablending($canvas, true);
        imagecopy($canvas, $resized, $x, $y, 0, 0, $w, $h);
    }

    private static function pasteBarcode(
        \GdImage $canvas,
        array $obj,
        string $content,
        int $x,
        int $y,
        int $w,
        int $h,
        float $rate,
        float $dotScale
    ): void
    {
        $bcType  = strtoupper(str_replace(['-', '_'], '', $obj['barcodeType'] ?? 'CODE128'));
        $bcMap   = [
            'CODE128' => BarcodeGeneratorPNG::TYPE_CODE_128,
            'CODE39'  => BarcodeGeneratorPNG::TYPE_CODE_39,
            'CODE93'  => BarcodeGeneratorPNG::TYPE_CODE_93,
            'EAN13'   => BarcodeGeneratorPNG::TYPE_EAN_13,
            'EAN8'    => BarcodeGeneratorPNG::TYPE_EAN_8,
            'UPCA'    => BarcodeGeneratorPNG::TYPE_UPC_A,
            'UPC'     => BarcodeGeneratorPNG::TYPE_UPC_A,
            'ITF'     => BarcodeGeneratorPNG::TYPE_INTERLEAVED_2_5,
            'CODABAR' => BarcodeGeneratorPNG::TYPE_CODABAR,
        ];
        $type    = $bcMap[$bcType] ?? BarcodeGeneratorPNG::TYPE_CODE_128;
        $textPos = $obj['barcodeTextPosition'] ?? 'none';
        $fontSize = max((int)round(8 * $dotScale), (int)round((float)($obj['fontSize'] ?? 12) * $rate));
        $fontPath = self::findFontPathForText($obj['fontFamily'] ?? null, $content);
        $labelHeight = self::barcodeLabelHeight($content, $textPos, $fontPath, $fontSize, $dotScale);
        $barcodeHeight = max(1, $h - $labelHeight);

        $gen = new BarcodeGeneratorPNG();
        $png = $gen->getBarcode($content, $type, 1, $barcodeHeight, [0, 0, 0]);
        $bcImg = imagecreatefromstring($png);
        if (!$bcImg) {
            throw new \RuntimeException('条形码 PNG 解析失败');
        }

        $layout = imagecreatetruecolor($w, $h);
        imagealphablending($layout, false);
        imagesavealpha($layout, true);
        $transparent = imagecolorallocatealpha($layout, 255, 255, 255, 127);
        imagefill($layout, 0, 0, $transparent);
        imagealphablending($layout, true);
        $white = imagecolorallocate($layout, 255, 255, 255);

        $barcodeTop = $textPos === 'top' ? $labelHeight : 0;
        imagefilledrectangle($layout, 0, $barcodeTop, $w - 1, $barcodeTop + $barcodeHeight - 1, $white);
        imagecopyresized($layout, $bcImg, 0, $barcodeTop, 0, 0, $w, $barcodeHeight, imagesx($bcImg), imagesy($bcImg));

        if ($labelHeight > 0) {
            $labelTop = $textPos === 'top' ? 0 : $barcodeHeight;
            imagefilledrectangle($layout, 0, $labelTop, $w - 1, $labelTop + $labelHeight - 1, $white);
            self::drawBarcodeLabel($layout, $content, $fontPath, $fontSize, $labelTop, $labelHeight, $dotScale);
        }

        ['image' => $finalImg, 'x' => $dstX, 'y' => $dstY] = self::rotateCodeImage(
            $layout,
            $x,
            $y,
            $w,
            $h,
            (float)($obj['angle'] ?? 0)
        );
        imagealphablending($canvas, true);
        imagecopy($canvas, $finalImg, $dstX, $dstY, 0, 0, imagesx($finalImg), imagesy($finalImg));
    }

    private static function barcodeLabelHeight(
        string $content,
        string $textPos,
        ?string $fontPath,
        int $fontSize,
        float $dotScale
    ): int
    {
        if ($textPos === 'none' || $content === '') {
            return 0;
        }

        if ($fontPath && file_exists($fontPath)) {
            $bbox = imagettfbbox($fontSize, 0, $fontPath, $content);
            if (is_array($bbox)) {
                $textHeight = abs($bbox[7] - $bbox[1]);
                return max((int)round(12 * $dotScale), $textHeight + (int)round(6 * $dotScale));
            }
        }

        return max((int)round(12 * $dotScale), imagefontheight(5) + (int)round(4 * $dotScale));
    }

    private static function drawBarcodeLabel(
        \GdImage $img,
        string $content,
        ?string $fontPath,
        int $fontSize,
        int $top,
        int $height,
        float $dotScale
    ): void
    {
        $black = imagecolorallocate($img, 0, 0, 0);
        $imgW  = imagesx($img);

        if ($fontPath && file_exists($fontPath)) {
            $drawFontSize = $fontSize;
            $bbox = imagettfbbox($drawFontSize, 0, $fontPath, $content);
            $sidePadding = max(4, (int)round(4 * $dotScale));
            $minimumFontSize = max(6, (int)round(6 * $dotScale));
            while (is_array($bbox)
                && abs($bbox[4] - $bbox[0]) > max($sidePadding, $imgW - $sidePadding)
                && $drawFontSize > $minimumFontSize) {
                $drawFontSize--;
                $bbox = imagettfbbox($drawFontSize, 0, $fontPath, $content);
            }
            if (is_array($bbox)) {
                $textW = abs($bbox[4] - $bbox[0]);
                $textH = abs($bbox[7] - $bbox[1]);
                $textX = max(0, (int)(($imgW - $textW) / 2));
                $baseY = $top + max($drawFontSize, (int)(($height + $textH) / 2));
                imagettftext($img, $drawFontSize, 0, $textX, $baseY, $black, $fontPath, $content);
                return;
            }
        }

        $font = 5;
        $textW = imagefontwidth($font) * strlen($content);
        $textH = imagefontheight($font);
        $textX = max(0, (int)(($imgW - $textW) / 2));
        $textY = $top + max(0, (int)(($height - $textH) / 2));
        imagestring($img, $font, $textX, $textY, $content, $black);
    }

    /**
     * Matches Java's special-case offsets for 90/180/270 degree barcode rotation.
     *
     * @return array{image:\GdImage,x:int,y:int}
     */
    private static function rotateCodeImage(\GdImage $img, int $x, int $y, int $w, int $h, float $angle): array
    {
        if ($angle <= 5) {
            return ['image' => $img, 'x' => $x, 'y' => $y];
        }

        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 255, 255, 255, 127);

        if ($angle > 85 && $angle < 95) {
            $rotated = imagerotate($img, 270, $transparent);
            imagesavealpha($rotated, true);
            return ['image' => $rotated, 'x' => $x - $h, 'y' => $y];
        }
        if ($angle > 175 && $angle < 185) {
            $rotated = imagerotate($img, 180, $transparent);
            imagesavealpha($rotated, true);
            return ['image' => $rotated, 'x' => $x - $w, 'y' => $y - $h];
        }
        if ($angle > 265 && $angle < 275) {
            $rotated = imagerotate($img, 90, $transparent);
            imagesavealpha($rotated, true);
            return ['image' => $rotated, 'x' => $x, 'y' => $y - $w];
        }
        if ($angle > 355) {
            return ['image' => $img, 'x' => $x, 'y' => $y];
        }

        $rotated = imagerotate($img, 360 - $angle, $transparent);
        imagesavealpha($rotated, true);
        $sqrt = sqrt(($w ** 2) + ($h ** 2)) * 0.5;
        $w2 = cos(deg2rad($angle + 45)) * $sqrt;
        $h2 = sin(deg2rad($angle + 45)) * $sqrt;
        $x0 = $x + $w2;
        $y0 = $y + $h2;
        $x1 = $x0 - (cos(deg2rad(45)) * $sqrt);
        $y1 = $y0 - (sin(deg2rad(45)) * $sqrt);

        return ['image' => $rotated, 'x' => (int)round($x1), 'y' => (int)round($y1)];
    }

    // -------------------------------------------------------------------------
    // 图片元素 (对应 Java TsplImageUtil.writeImage)
    // -------------------------------------------------------------------------

    private static function drawImage(\GdImage $canvas, array $obj, array $renderData, float $rate): void
    {
        $left = (int)((float)($obj['left'] ?? 0) * $rate);
        $top  = (int)((float)($obj['top']  ?? 0) * $rate);

        $componentType = $obj['componentType'] ?? '';
        $src = ($componentType === 'imagedata')
            ? self::getContent($obj, $renderData)
            : (string)($obj['src'] ?? '');

        if (!$src) return;
        $src = HexUtils::removeBase64Header($src);
        if (!$src) return;

        $bytes = base64_decode($src, true);
        if ($bytes === false) {
            throw new \RuntimeException('图片 Base64 解码失败');
        }

        $srcImg = imagecreatefromstring($bytes);
        if (!$srcImg) {
            throw new \RuntimeException('图片内容无法解析');
        }

        // Java: resize by srcW * scaleX * rate, srcH * scaleY * rate
        $scaleX  = (float)($obj['scaleX'] ?? 1);
        $scaleY  = (float)($obj['scaleY'] ?? 1);
        $srcW    = imagesx($srcImg);
        $srcH    = imagesy($srcImg);
        $dstW    = (int)round($srcW * $scaleX * $rate);
        $dstH    = (int)round($srcH * $scaleY * $rate);
        if ($dstW <= 0 || $dstH <= 0) return;

        $resized = imagecreatetruecolor($dstW, $dstH);
        $white   = imagecolorallocate($resized, 255, 255, 255);
        imagefill($resized, 0, 0, $white);
        imagecopyresampled($resized, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        $angle = (float)($obj['angle'] ?? 0);
        if ($angle > 5) {
            $rot = 0;
            if ($angle > 85  && $angle < 95)  { $rot = 270; $left -= $dstH; }
            elseif ($angle > 175 && $angle < 185) { $rot = 180; $left -= $dstW; $top -= $dstH; }
            elseif ($angle > 265 && $angle < 275) { $rot = 90;  $top  -= $dstW; }
            if ($rot) {
                $resized = imagerotate($resized, $rot, imagecolorallocate($resized, 255, 255, 255));
            }
        }

        imagecopy($canvas, $resized, $left, $top, 0, 0, imagesx($resized), imagesy($resized));
    }

    // -------------------------------------------------------------------------
    // 线条 (对应 Java TsplImageUtil.writeLine)
    // -------------------------------------------------------------------------

    private static function drawLine(\GdImage $img, array $obj, float $rate, float $dotScale = 1.0): void
    {
        $scaleX      = (float)($obj['scaleX'] ?? 1);
        $left        = (float)($obj['left']   ?? 0) * $rate;
        $top         = (float)($obj['top']    ?? 0) * $rate;
        $width       = (float)($obj['width']  ?? 0) * $scaleX * $rate;
        $angle       = (float)($obj['angle']  ?? 0);
        $rawStrokeWidth = (float)($obj['strokeWidth'] ?? 1);
        $strokeWidth = max(1, $dotScale === 1.0
            ? (int)$rawStrokeWidth
            : (int)round($rawStrokeWidth * $dotScale));
        $black       = imagecolorallocate($img, 0, 0, 0);

        if ($angle > 5) {
            $x2 = (int)($left + cos(deg2rad($angle)) * $width);
            $y2 = (int)($top  + sin(deg2rad($angle)) * $width);
        } else {
            $x2 = (int)($left + $width);
            $y2 = (int)$top;
        }

        imagesetthickness($img, $strokeWidth);
        if ($dotScale > 1.0 && ($obj['lineType'] ?? '') === 'dotted') {
            self::drawDottedLine(
                $img,
                (int)round($left),
                (int)round($top),
                $x2,
                $y2,
                max(1, (int)round(16 * $dotScale)),
                max(1, (int)round(4 * $dotScale)),
                $black
            );
        } else {
            imageline($img, (int)$left, (int)$top, $x2, $y2, $black);
        }
        imagesetthickness($img, 1);
    }

    private static function drawDottedLine(
        \GdImage $img,
        int $x1,
        int $y1,
        int $x2,
        int $y2,
        int $dashLength,
        int $gapLength,
        int $color
    ): void {
        $dx = $x2 - $x1;
        $dy = $y2 - $y1;
        $length = hypot($dx, $dy);
        if ($length <= 0) {
            imagesetpixel($img, $x1, $y1, $color);
            return;
        }

        $step = $dashLength + $gapLength;
        for ($offset = 0; $offset < $length; $offset += $step) {
            $end = min($length, $offset + $dashLength);
            imageline(
                $img,
                (int)round($x1 + $dx * $offset / $length),
                (int)round($y1 + $dy * $offset / $length),
                (int)round($x1 + $dx * $end / $length),
                (int)round($y1 + $dy * $end / $length),
                $color
            );
        }
    }

    // -------------------------------------------------------------------------
    // 矩形 / 椭圆 (对应 Java TsplImageUtil.writeRect / writeEllipse)
    // -------------------------------------------------------------------------

    private static function drawRect(
        \GdImage $img,
        array $obj,
        float $rate,
        bool $oval = false,
        float $dotScale = 1.0
    ): void
    {
        $scaleX      = (float)($obj['scaleX'] ?? 1);
        $scaleY      = (float)($obj['scaleY'] ?? 1);
        $left        = (float)($obj['left']   ?? 0) * $rate;
        $top         = (float)($obj['top']    ?? 0) * $rate;
        $width       = (float)($obj['width']  ?? 0) * $scaleX * $rate;
        $height      = (float)($obj['height'] ?? 0) * $scaleY * $rate;
        $fill        = (string)($obj['fill']  ?? '');
        $rawStrokeWidth = (float)($obj['strokeWidth'] ?? 1);
        $strokeWidth = max(1, $dotScale === 1.0
            ? (int)$rawStrokeWidth
            : (int)round($rawStrokeWidth * $dotScale));
        $black       = imagecolorallocate($img, 0, 0, 0);

        $x1 = (int)$left;
        $y1 = (int)$top;
        $x2 = (int)($left + $width);
        $y2 = (int)($top  + $height);
        $cx = (int)($left + $width  / 2);
        $cy = (int)($top  + $height / 2);

        imagesetthickness($img, $strokeWidth);
        if ($oval) {
            if ($fill === 'black') imagefilledellipse($img, $cx, $cy, (int)$width, (int)$height, $black);
            else                   self::drawEllipseOutline($img, $cx, $cy, (int)$width, (int)$height, $strokeWidth, $black);
        } else {
            if ($fill === 'black') imagefilledrectangle($img, $x1, $y1, $x2, $y2, $black);
            else                   imagerectangle($img, $x1, $y1, $x2, $y2, $black);
        }
        imagesetthickness($img, 1);
    }

    /**
     * PHP GD 的 imageellipse() 会忽略 imagesetthickness()，线宽 > 1 时通过透明镂空层绘制描边，
     * 避免覆盖椭圆内部已渲染内容，并确保 203/300 DPI 下描边粗细准确。
     */
    private static function drawEllipseOutline(
        \GdImage $img,
        int $cx,
        int $cy,
        int $width,
        int $height,
        int $strokeWidth,
        int $color
    ): void {
        if ($width <= 0 || $height <= 0) {
            return;
        }
        if ($strokeWidth <= 1) {
            imageellipse($img, $cx, $cy, $width, $height, $color);
            return;
        }

        $outerW = $width + $strokeWidth - 1;
        $outerH = $height + $strokeWidth - 1;
        $innerW = $width - $strokeWidth - 1;
        $innerH = $height - $strokeWidth - 1;

        $layerW = $outerW + 4;
        $layerH = $outerH + 4;
        $layer = imagecreatetruecolor($layerW, $layerH);
        imagealphablending($layer, false);
        imagesavealpha($layer, true);
        $transparent = imagecolorallocatealpha($layer, 255, 255, 255, 127);
        imagefill($layer, 0, 0, $transparent);

        $rgb = imagecolorsforindex($img, $color);
        $strokeColor = imagecolorallocate($layer, $rgb['red'], $rgb['green'], $rgb['blue']);
        $lcx = intdiv($layerW, 2);
        $lcy = intdiv($layerH, 2);
        imagefilledellipse($layer, $lcx, $lcy, $outerW, $outerH, $strokeColor);
        if ($innerW > 0 && $innerH > 0) {
            imagefilledellipse($layer, $lcx, $lcy, $innerW, $innerH, $transparent);
        }

        imagealphablending($img, true);
        imagecopy($img, $layer, $cx - $lcx, $cy - $lcy, 0, 0, $layerW, $layerH);
    }

    // -------------------------------------------------------------------------
    // 主渲染函数 (对应 Java KuaimaiClient.tsplInstruct(replaceData, data, printTimes))
    // -------------------------------------------------------------------------

    /**
     * @param array $templateData  getTemplate() 返回的 data 数组
     * @param array $renderData    单组渲染数据（renderDataArray 中的一个元素）
     */
    public static function render(array $templateData, array $renderData): \GdImage
    {
        return self::renderAtDpi($templateData, $renderData, 8, 1.0);
    }

    /**
     * 300dpi 独立入口。模板仍使用原 203dpi 画布模型，直接按 12 dots/mm 渲染目标点阵。
     */
    public static function render300Dpi(array $templateData, array $renderData): \GdImage
    {
        return self::renderAtDpi($templateData, $renderData, 12, 1.5);
    }

    private static function renderAtDpi(
        array $templateData,
        array $renderData,
        int $dotsPerMm,
        float $dotScale
    ): \GdImage
    {
        $tagConfig    = self::parseJson($templateData['tagConfig']    ?? []);
        $templateInfo = self::parseJson($templateData['templateData'] ?? []);

        $widthMm  = (float)($tagConfig['width']  ?? 75);
        $heightMm = (float)($tagConfig['height'] ?? 100);
        $printDir = (float)($tagConfig['printDirection'] ?? 0);

        $canvasW = max(1, (int)round($widthMm * $dotsPerMm));
        $canvasH = max(1, (int)round($heightMm * $dotsPerMm));

        // rate 计算（对应 Java viewportTransform）。模板画布默认按 203dpi（8 dots/mm）基准定义。
        $viewport         = self::parseJsonArray($templateInfo['viewportTransform'] ?? []);
        $canvasZoom       = (float)($viewport[0] ?? 1.0);
        $defaultTemplateW = $widthMm * 8.0;
        $templateW        = array_key_exists('width', $templateInfo)
            && $templateInfo['width'] !== null
            && $templateInfo['width'] !== ''
            ? (float)$templateInfo['width']
            : $defaultTemplateW;
        $realW            = $canvasZoom > 0 ? $templateW / $canvasZoom : $templateW;
        $rate             = $realW > 0 ? ($widthMm * $dotsPerMm) / $realW : $dotScale;

        // Java: TYPE_3BYTE_BGR, 白色背景
        $img   = imagecreatetruecolor($canvasW, $canvasH);
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $white);


        $objects = self::parseJsonArray($templateInfo['objects'] ?? []);
        foreach ($objects as $obj) {
            if (!is_array($obj)) continue;
            try {
                match ($obj['type'] ?? '') {
                    'textbox' => self::drawText($img, $obj, $renderData, $rate, $dotScale),
                    'image'   => match ($obj['componentType'] ?? '') {
                        'qrcode', 'barcode' => self::drawCode($img, $obj, $renderData, $rate, $dotScale),
                        default             => self::drawImage($img, $obj, $renderData, $rate),
                    },
                    'line'    => self::drawLine($img, $obj, $rate, $dotScale),
                    'rect'    => self::drawRect($img, $obj, $rate, false, $dotScale),
                    'ellipse' => self::drawRect($img, $obj, $rate, true, $dotScale),
                    default   => null,
                };
            } catch (\Throwable $e) {
                self::handleObjectRenderError($obj, $e);
            }
        }

        // 旋转（对应 Java rotateImage）
        if ($printDir > 5) {
            $rotated = imagerotate($img, -(float)$printDir, $white);
            if ($rotated) $img = $rotated;
        }

        return $img;
    }

    // -------------------------------------------------------------------------
    // 工具方法
    // -------------------------------------------------------------------------

    private static function parseJson(mixed $v): array
    {
        if (is_array($v)) return $v;
        if (is_string($v)) return json_decode($v, true) ?? [];
        return [];
    }

    private static function parseJsonArray(mixed $v): array
    {
        $r = self::parseJson($v);
        return array_is_list($r) ? $r : [];
    }
}
