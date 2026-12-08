<?php
/**
 * 本外掛的 Hub client 保管契約：只讀檔案，不載入 WordPress 或產品程式。
 *
 * FABLE-384：full client 固定版本、完整 bytes 清單及核心消費面分開核對。
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$pass = 0;
$fail = 0;
function ys_hub_owner_check(bool $ok, string $label): void {
    global $pass, $fail;
    $ok ? ++$pass : ++$fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
}
function ys_hub_owner_read(string $path): string {
    if (!is_file($path) || !is_readable($path)) {
        return '';
    }
    $bytes = file_get_contents($path);
    return is_string($bytes) ? $bytes : '';
}
function ys_hub_owner_sorted(mixed $value): mixed {
    if (!is_array($value)) {
        return $value;
    }
    if (!array_is_list($value)) {
        ksort($value, SORT_STRING);
    }
    foreach ($value as $key => $item) {
        $value[$key] = ys_hub_owner_sorted($item);
    }
    return $value;
}
function ys_hub_owner_literal_defines(string $source, string $name): array {
    $tokens = array_values(array_filter(token_get_all($source), static function ($token): bool {
        return !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    }));
    $values = [];
    for ($i = 0; $i + 5 < count($tokens); ++$i) {
        if (!is_array($tokens[$i]) || T_STRING !== $tokens[$i][0] || 'define' !== strtolower($tokens[$i][1])
            || '(' !== $tokens[$i + 1] || ',' !== $tokens[$i + 3]) {
            continue;
        }
        $args = [];
        foreach ([$tokens[$i + 2]] as $token) {
            if (!is_array($token) || T_CONSTANT_ENCAPSED_STRING !== $token[0]) {
                $args = [];
                break;
            }
            $literal = substr($token[1], 1, -1);
            if (1 !== preg_match('/^[A-Za-z0-9_.-]+$/D', $literal)) {
                $args = [];
                break;
            }
            $args[] = $literal;
        }
        if (1 === count($args) && $name === $args[0]) {
            $token = $tokens[$i + 4];
            $literal = is_array($token) && T_CONSTANT_ENCAPSED_STRING === $token[0] ? substr($token[1], 1, -1) : null;
            $values[] = is_string($literal) && 1 === preg_match('/^[A-Za-z0-9_.-]+$/D', $literal)
                && ')' === $tokens[$i + 5] ? $literal : ['non_literal_definition' => true];
        }
    }
    return $values;
}
function ys_hub_owner_code(string $source): string {
    $out = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($token) ? $token[1] : $token;
    }
    return $out;
}

try {
    $manifest = json_decode(ys_hub_owner_read($root . '/tests/fixtures/hub-client-2.0.7-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($manifest)) {
        throw new RuntimeException('owner manifest must be an object');
    }
    ys_hub_owner_check('ys-addon-hub-client-owner/v1' === ($manifest['schema'] ?? null), 'H0 local manifest schema');
    ys_hub_owner_check('ys-cart-jkopay' === ($manifest['plugin'] ?? null)
        && 'tests/regression/v30001_hub_client_consumer_contract.php' === ($manifest['owner'] ?? null), 'H0 owner belongs to this addon');
    $copy = $manifest;
    $copy['integrity']['manifest_sha256'] = '';
    $canonical = json_encode(ys_hub_owner_sorted($copy), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    ys_hub_owner_check(hash('sha256', $canonical) === ($manifest['integrity']['manifest_sha256'] ?? null), 'H0 manifest self hash');

    $bundle = $manifest['bundle'] ?? [];
    $bundleRoot = $root . '/vendor/yangsheep/ys-plugin-hub-client';
    $declared = $bundle['files'] ?? [];
    ys_hub_owner_check('vendor/yangsheep/ys-plugin-hub-client' === ($bundle['root'] ?? null)
        && '2.0.7' === ($bundle['version'] ?? null) && 'full' === ($bundle['mode'] ?? null)
        && 19 === ($bundle['file_count'] ?? null) && is_array($declared) && 19 === count($declared), 'F384 full 2.0.7 has exactly 19 declared files');
    $expected = [];
    $safe = is_array($declared);
    foreach (is_array($declared) ? $declared : [] as $entry) {
        $path = $entry['path'] ?? null;
        if (!is_string($path) || '' === $path || str_starts_with($path, '/') || str_contains($path, '\\')
            || str_contains($path, ':') || [] !== array_intersect(['', '.', '..'], explode('/', $path)) || isset($expected[$path])
            || !is_int($entry['bytes'] ?? null) || $entry['bytes'] < 0 || !is_string($entry['sha256'] ?? null)
            || 1 !== preg_match('/^[a-f0-9]{64}$/D', $entry['sha256'])) {
            $safe = false;
            continue;
        }
        $expected[$path] = $entry;
    }
    ys_hub_owner_check($safe && 19 === count($expected), 'H0 inventory paths are local and unique');
    ksort($expected, SORT_STRING);
    $actual = [];
    $noLinks = is_dir($bundleRoot) && !is_link($bundleRoot);
    if ($noLinks) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bundleRoot, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isLink()) {
                $noLinks = false;
                continue;
            }
            if (!$file->isFile()) {
                continue;
            }
            $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($bundleRoot) + 1));
            $bytes = ys_hub_owner_read($file->getPathname());
            $actual[$path] = ['path' => $path, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
    }
    ksort($actual, SORT_STRING);
    ys_hub_owner_check($noLinks && array_keys($expected) === array_keys($actual), 'H0 actual bundle contains exactly the pinned paths');
    $same = array_keys($expected) === array_keys($actual);
    $rows = '';
    foreach ($actual as $path => $entry) {
        $same = $same && ($expected[$path]['bytes'] ?? null) === $entry['bytes']
            && ($expected[$path]['sha256'] ?? null) === $entry['sha256'];
        $rows .= $path . "\t" . $entry['bytes'] . "\t" . $entry['sha256'] . "\n";
    }
    ys_hub_owner_check($same && hash('sha256', $rows) === ($bundle['file_manifest_sha256'] ?? null), 'H0 raw bundle bytes and manifest digest agree');
    $loader = ys_hub_owner_read($bundleRoot . '/ys-plugin-hub-client.php');
    ys_hub_owner_check(['2.0.7'] === ys_hub_owner_literal_defines($loader, 'YS_HUB_CLIENT_VERSION'), 'F384 loader defines literal version 2.0.7 exactly once');
    ys_hub_owner_check([] === ys_hub_owner_literal_defines($loader, 'YS_HUB_CLIENT_INSTALL_ONLY'), 'F384 addon full loader does not enable install-only');
    $rest = ys_hub_owner_code(ys_hub_owner_read($bundleRoot . '/src/Admin/YSHubRestController.php'));
    $facade = ys_hub_owner_code(ys_hub_owner_read($bundleRoot . '/src/YSPluginHubClient.php'));
    ys_hub_owner_check(1 === preg_match("~self::register_route\\(\\s*'/marketplace'\\s*,\\s*WP_REST_Server::READABLE\\s*,~", $rest), 'F384 consumer GET marketplace route is registered');
    ys_hub_owner_check(1 === preg_match("~self::register_route\\(\\s*'/plugins/install'\\s*,\\s*WP_REST_Server::CREATABLE\\s*,~", $rest), 'F384 consumer POST plugins/install route is registered');
    ys_hub_owner_check(str_contains($facade, "'ys-toolbox'") && str_contains($facade, 'add_menu_page('), 'F384 facade registers ys-toolbox menu');
    ys_hub_owner_check(str_contains($facade, 'YSUpdateChecker::init();')
        && is_file($bundleRoot . '/src/Updater/YSUpdateChecker.php') && is_file($bundleRoot . '/src/Updater/YSPluginInfo.php'), 'F384 full client retains addon updater');
    ys_hub_owner_check(!file_exists($bundleRoot . '/src/Admin/YSHubAjaxHandler.php'), 'F384 retired AJAX handler is absent');
    $release = $manifest['release'] ?? [];
    $main = ys_hub_owner_read($root . '/ys-cart-jkopay.php');
    $changelog = ys_hub_owner_read($root . '/CHANGELOG.md');
    $headerOk = 1 === preg_match('/^\s*\*\s*Version:\s*([0-9]+\.[0-9]+\.[0-9]+)\s*$/m', $main, $header);
    $logOk = 1 === preg_match('/^##\s+\[?([0-9]+\.[0-9]+\.[0-9]+)\]?/m', $changelog, $log);
    ys_hub_owner_check($headerOk && $logOk && 'YS_CART_JKOPAY_VERSION' === ($release['constant'] ?? null)
        && 'ys-cart-jkopay.php' === ($release['entry'] ?? null) && ($release['version'] ?? null) === $header[1]
        && [$header[1]] === ys_hub_owner_literal_defines($main, 'YS_CART_JKOPAY_VERSION') && $header[1] === $log[1], 'H0 addon header constant and first release heading agree');
} catch (Throwable $error) {
    ys_hub_owner_check(false, 'H0 owner input is readable: ' . $error->getMessage());
}
echo $pass . ' PASS / ' . $fail . " FAIL\n";
exit($fail ? 1 : 0);
