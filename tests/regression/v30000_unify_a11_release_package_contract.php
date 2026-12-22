<?php
/** Giveme 發版包契約：使用本版完整包名，必含兩種設定頁，拒收開發材料。 */
declare( strict_types=1 );
$root = dirname( __DIR__, 2 );
$main = (string) file_get_contents( $root . '/ys-cart-giveme-einvoice.php' );
preg_match( '/^[ \t]*\*[ \t]*Version:[ \t]*([^\r\n]+)/m', $main, $header );
$version = trim( (string) ( $header[1] ?? '' ) );
if ( '' === $version ) { fwrite( STDERR, "Cannot read Giveme version.\n" ); exit( 1 ); }
$zipPath = $root . '/artifacts/ys-cart-giveme-einvoice-' . $version . '.zip';
if ( ! is_file( $zipPath ) ) { fwrite( STDERR, "HOST_GATE: no Giveme package built for {$version}; no release was performed.\n" ); exit( 2 ); }
if ( ! class_exists( 'ZipArchive' ) ) { fwrite( STDERR, "HOST_GATE: ZipArchive extension is required.\n" ); exit( 2 ); }
$zip = new ZipArchive();
if ( true !== $zip->open( $zipPath ) ) { fwrite( STDERR, "Unable to open Giveme package.\n" ); exit( 1 ); }
$names = [];
for ( $i = 0; $i < $zip->numFiles; ++$i ) { $names[] = (string) $zip->getNameIndex( $i ); }
// 本版 ZIP 必須與測試清單裡的完整 Hub 用戶端位元組相同；不是只看 loader 存在。
$hubPrefix = 'ys-cart-giveme-einvoice/vendor/yangsheep/ys-plugin-hub-client/';
$ownerPath = $root . '/tests/fixtures/hub-client-2.0.11-manifest.json';
$ownerBytes = is_file($ownerPath) ? file_get_contents($ownerPath) : false;
$owner = is_string($ownerBytes) ? json_decode($ownerBytes, true) : null;
if (!is_array($owner) || 'ys-cart-giveme-einvoice' !== ($owner['plugin'] ?? null)
    || '2.0.11' !== ($owner['bundle']['version'] ?? null) || 23 !== ($owner['bundle']['file_count'] ?? null)) {
    fwrite(STDERR, "Release ZIP Hub owner manifest is missing or invalid.\n");
    exit(1);
}
$hubExpected = [];
foreach (($owner['bundle']['files'] ?? []) as $row) {
    $path = $row['path'] ?? null;
    if (!is_string($path) || isset($hubExpected[$path])) {
        fwrite(STDERR, "Release ZIP Hub manifest has invalid or duplicate paths.\n");
        exit(1);
    }
    $hubExpected[$path] = ['bytes' => $row['bytes'] ?? null, 'sha256' => $row['sha256'] ?? null];
}
$hubActual = [];
foreach ($names as $index => $entry) {
    if (!str_starts_with($entry, $hubPrefix) || str_ends_with($entry, '/')) {
        continue;
    }
    $path = substr($entry, strlen($hubPrefix));
    $bytes = $zip->getFromIndex($index);
    if (!is_string($bytes) || isset($hubActual[$path])) {
        fwrite(STDERR, "Release ZIP Hub entry cannot be read or is duplicated.\n");
        exit(1);
    }
    $hubActual[$path] = ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
}
ksort($hubExpected, SORT_STRING);
ksort($hubActual, SORT_STRING);
$hubRows = '';
foreach ($hubActual as $path => $row) {
    $hubRows .= $path . "\t" . $row['bytes'] . "\t" . $row['sha256'] . "\n";
}
if (23 !== count($hubExpected) || $hubExpected !== $hubActual
    || hash('sha256', $hubRows) !== ($owner['bundle']['file_manifest_sha256'] ?? null)
    || isset($hubActual['src/Admin/YSHubAjaxHandler.php'])) {
    fwrite(STDERR, "Release ZIP Hub files differ from the pinned full 2.0.11 bundle.\n");
    exit(1);
}

$zip->close();
$mustHave = [
    'ys-cart-giveme-einvoice/ys-cart-giveme-einvoice.php',
    'ys-cart-giveme-einvoice/manifest.php',
    'ys-cart-giveme-einvoice/README.md',
    'ys-cart-giveme-einvoice/LICENSE',
    'ys-cart-giveme-einvoice/src/Admin/YSGivemeAdmin.php',
    'ys-cart-giveme-einvoice/src/YSGivemePlugin.php',
    'ys-cart-giveme-einvoice/src/Providers/YSGivemeInvoiceProvider.php',
    'ys-cart-giveme-einvoice/templates/admin/settings.php',
    'ys-cart-giveme-einvoice/templates/admin/settings-kh.php',
    'ys-cart-giveme-einvoice/sdk/ys-cart-giveme-einvoice-headless.js',
    'ys-cart-giveme-einvoice/skills/ys-cart-giveme-einvoice-headless.md',
    'ys-cart-giveme-einvoice/languages/ys-cart-giveme-einvoice-zh_TW.po',
    'ys-cart-giveme-einvoice/vendor/autoload.php',
    'ys-cart-giveme-einvoice/vendor/yangsheep/ys-plugin-hub-client/ys-plugin-hub-client.php',
    'ys-cart-giveme-einvoice/vendor/yangsheep/ys-plugin-hub-client/src/Admin/YSHubRestController.php',
    'ys-cart-giveme-einvoice/vendor/yangsheep/ys-plugin-hub-client/src/Admin/YSToolboxMenuNormalizer.php',
];
foreach ( $mustHave as $entry ) {
    if ( ! in_array( $entry, $names, true ) ) { fwrite( STDERR, 'Release zip missing required entry: ' . $entry . "\n" ); exit( 1 ); }
}
foreach ( $names as $entry ) {
    if ( preg_match( '#^ys-cart-giveme-einvoice/(?:\.git|\.github|artifacts|bin|tests|tmp|outputs|node_modules)/|^ys-cart-giveme-einvoice/(?:\.env(?:\..*)?|composer\.(?:json|lock))$|\.(?:log|tmp)$#', $entry ) ) {
        fwrite( STDERR, 'Release zip includes forbidden entry: ' . $entry . "\n" ); exit( 1 );
    }
}
echo "v30000_unify_a11_release_package_contract passed\n";
