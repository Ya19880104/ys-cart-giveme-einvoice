<?php
/** 設定頁：較舊 YS CART 的畫面和 0.1.2 逐位元組相同（說明文字的更動列在 fixture 的 text_changes）、真實外掛啟動、唯讀呈現及逐表單對照。 */
declare( strict_types=1 );
$root = dirname( __DIR__, 2 );
$fixture_path = $root . '/tests/fixtures/unify-a11/legacy.json';
$fixture = json_decode( file_get_contents( $fixture_path ), true, 512, JSON_THROW_ON_ERROR );
$core = $argv[1] ?? getenv( 'YS_CART_CORE_ROOT' );
if ( ! is_string( $core ) || ! is_file( $core . '/tests/Support/src-autoload.php' ) ) { fwrite( STDERR, "HOST_GATE: pass the V3 core object export as the first argument or YS_CART_CORE_ROOT.\n" ); exit( 2 ); }
foreach ( [ $fixture['source'], $fixture['plugin_source'], $fixture['provider_source'], $fixture['legacy_template'], $fixture['kh_template'] ] as $relative ) {
	if ( str_contains( file_get_contents( $root . '/' . $relative ), "\r\n" ) ) { fwrite( STDERR, "HOST_GATE: CRLF input {$relative}; run an exact Git-object export; do not normalize a golden.\n" ); exit( 2 ); }
}
$run_dir = sys_get_temp_dir() . '/ys-a11-' . $fixture['slug'] . '-' . gmdate( 'Ymd\THis\Z' ) . '-' . getmypid();
if ( ! mkdir( $run_dir, 0777, true ) ) { throw new RuntimeException( 'Cannot retain renderer raw.' ); }
$pass = $fail = 0;
function a11_check( string $name, bool $ok ): void { global $pass, $fail; if ( $ok ) { ++$pass; echo "[PASS] {$name}\n"; } else { ++$fail; echo "[FAIL] {$name}\n"; } }
function a11_probe( string $mode, array $case ): array {
	global $root, $fixture_path, $run_dir, $core;
	$out = $run_dir . '/' . $case['id'] . '-' . $mode;
	$command = [ PHP_BINARY, '-n', '-d', 'sys_temp_dir=' . sys_get_temp_dir(), $root . '/tests/Support/unify-a11-render-probe.php', $root, $mode, base64_encode( json_encode( $case, JSON_THROW_ON_ERROR ) ), $fixture_path ];
	$p = proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $out . '.stdout', 'x' ], 2 => [ 'file', $out . '.stderr', 'x' ] ], $pipes, $root, [ 'YS_CART_CORE_ROOT' => $core ] + getenv(), [ 'bypass_shell' => true, 'create_new_console' => false ] );
	if ( ! is_resource( $p ) ) { throw new RuntimeException( 'Cannot run renderer.' ); }
	fclose( $pipes[0] ); $rc = proc_close( $p ); $error = file_get_contents( $out . '.stderr' );
	if ( 0 !== $rc || '' !== $error ) { throw new RuntimeException( 'Renderer failed: ' . $out . ' rc=' . $rc . ' ' . $error ); }
	return json_decode( file_get_contents( $out . '.stdout' ), true, 512, JSON_THROW_ON_ERROR );
}
function a11_dom( string $html ): array { $d = new DOMDocument(); libxml_use_internal_errors( true ); $d->loadHTML( '<?xml encoding="UTF-8">' . $html ); libxml_clear_errors(); return [ $d, new DOMXPath( $d ) ]; }
function a11_forms( string $html ): array {
	[ $d, $x ] = a11_dom( $html ); $forms = [];
	foreach ( $x->query( '//form' ) as $form ) {
		$row = [ 'method' => $form->getAttribute( 'method' ), 'action' => $form->getAttribute( 'action' ), 'controls' => [] ];
		foreach ( $x->query( './/input[@name]|.//select[@name]|.//textarea[@name]', $form ) as $n ) {
			$c = [ 'name' => $n->getAttribute( 'name' ), 'tag' => $n->tagName ];
			foreach ( [ 'id', 'type', 'value', 'autocomplete', 'placeholder', 'pattern', 'maxlength', 'min', 'max', 'step', 'spellcheck', 'rows' ] as $a ) { if ( $n->hasAttribute( $a ) ) { $c[ $a ] = $n->getAttribute( $a ); } }
			foreach ( [ 'checked', 'required', 'disabled', 'readonly' ] as $a ) { $c[ $a ] = $n->hasAttribute( $a ); }
			if ( 'select' === $n->tagName ) { $c['options'] = []; foreach ( $n->getElementsByTagName( 'option' ) as $o ) { $c['options'][] = [ $o->getAttribute( 'value' ), $o->hasAttribute( 'selected' ), $o->hasAttribute( 'disabled' ), trim( $o->textContent ) ]; } }
			if ( 'textarea' === $n->tagName ) { $c['text'] = $n->textContent; }
			$row['controls'][] = $c;
		}
		usort( $row['controls'], static fn( $a, $b ) => $a['name'] <=> $b['name'] ); $forms[] = $row;
	}
	return $forms;
}
$source = file_get_contents( $root . '/' . $fixture['source'] );
$template = file_get_contents( $root . '/' . $fixture['kh_template'] );
a11_check( 'Khamba template has zero handwritten HTML, ysca classes or layout class overrides', ! preg_match( '/<[A-Za-z!\/]|ysca-|class_extra|style_vars/', $template ) );
a11_check( 'Markup predicate detects the method and asks the exact P0 request predicate', str_contains( $source, "method_exists( YSAdminAssets::class, 'is_rebuilt_request' ) && YSAdminAssets::is_rebuilt_request()" ) );
$old_text = static fn( string $html ): string => str_replace( array_column( $fixture['text_changes'], 0 ), array_column( $fixture['text_changes'], 1 ), $html );
foreach ( $fixture['cases'] as $case ) {
	$label = $case['id']; $legacy = a11_probe( 'core2', $case );
	a11_check( $label . ' core without P0 method equals exact parent Git-object bytes', hash( 'sha256', $old_text( $legacy['html'] ) ) === $case['sha256'] && $legacy['status'] === $case['status'] );
	$old_v3 = a11_probe( 'v3-legacy', $case );
	a11_check( $label . ' V3 predicate false keeps the exact legacy bytes', $old_v3['html'] === $legacy['html'] && $old_v3['status'] === $legacy['status'] );
	$kh = a11_probe( 'kh', $case );
	a11_check( $label . ' predicate fixtures prove method absence, false and true separately', [ true, false, null ] === $legacy['predicate_fixture'] && [ true, true, false ] === $old_v3['predicate_fixture'] && [ true, true, true ] === $kh['predicate_fixture'] );
	a11_check( $label . ' actual plugin bootstrap opts in only this empty-action route', $kh['routes'] === [ 'another-addon' => [ 'edit' ], $fixture['page'] => [ '' ] ] && $kh['malformed_routes'] === [ $fixture['page'] => [ '' ] ] );
	a11_check( $label . ' original POST handlers stay registered', [] === array_diff( $fixture['handler_hooks'], $kh['actions'] ) );
	a11_check( $label . ' rendering does zero option writes and zero HTTP calls in all modes', 0 === $legacy['writes'] + $old_v3['writes'] + $kh['writes'] + $legacy['http'] + $old_v3['http'] + $kh['http'] );
	if ( 403 === $case['status'] ) { a11_check( $label . ' capability refusal emits no UI under the wp_die fixture', 403 === $kh['status'] && '' === $kh['html'] && '' === $legacy['html'] ); continue; }
	[ $d, $x ] = a11_dom( $kh['html'] ); [ $ld, $lx ] = a11_dom( $legacy['html'] );
	a11_check( $label . ' every POST form keeps its controls, values, options, nonce, action and validation', a11_forms( $kh['html'] ) === a11_forms( $legacy['html'] ) );
	a11_check( $label . ' form count and POST destination stay intact', $fixture['form_count'] === $x->query( '//form[@method="post" and @action="https://a11.example.test/wp-admin/admin-post.php"]' )->length );
	$secrets = ! str_contains( $kh['html'], 'A11-PLAINTEXT-SECRET' ) && ! str_contains( $kh['html'], $fixture['ciphertext'] );
	a11_check( $label . ' no stored ciphertext or plaintext secret enters the HTML', $secrets && 0 === $x->query( '//input[@type="password" and @value!=""]' )->length );
	a11_check( $label . ' actual core Partials emit Khamba cards and no legacy visual class', $x->query( '//*[contains(concat(" ",normalize-space(@class)," ")," card-x ")]' )->length > 0 && 0 === $x->query( '//*[contains(concat(" ",normalize-space(@class)," ")," card-body ") or contains(concat(" ",normalize-space(@class)," ")," ysca-input ") or contains(concat(" ",normalize-space(@class)," ")," btn-primary ")]' )->length );
	// 白名單對應固定核心元件的身分掛點與樣式；逐一掃描所有輸出 class。
	$allowed_classes = explode( ' ', 'alert alert-danger alert-success align-items-center align-middle bg-transparent border-0 btn-dark-x btn-soft card-head card-x column-gap-3 d-block d-flex flex-wrap form-check form-check-input form-check-label form-control form-label form-select form-switch form-text fw-bold fw-semibold gap-2 gap-3 invalid-feedback is-invalid lh-1 mb-0 ms-1 on p-0 p-2 pref-row row-gap-1 small tabs text-body text-body-secondary vstack ysca-btn ysca-btn--primary ysca-card ysca-field ysca-kh ysca-notice ysca-notice--danger ysca-notice--success ysca-stack-md ysca-switch-state__off ysca-switch-state__on ysca-tabs ysca-tabs--navigation' );
	$unknown_classes = []; foreach ( $x->query( '//*[@class]' ) as $n ) { foreach ( preg_split( '/\s+/', trim( $n->getAttribute( 'class' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $class ) { if ( ! in_array( $class, $allowed_classes, true ) ) { $unknown_classes[] = $class; } } }
	a11_check( $label . ' every emitted class belongs to the pinned core Partial vocabulary: ' . implode( ' ', array_unique( $unknown_classes ) ), [] === $unknown_classes );
	$unnamed = $unsafe = $dangling = $missing_text = 0;
	foreach ( $x->query( '//input[not(@type="hidden")]|//select|//textarea' ) as $n ) { $id = $n->getAttribute( 'id' ); if ( '' === $id || 0 === $x->query( '//label[@for="' . $id . '"]' )->length ) { ++$unnamed; } }
	foreach ( $x->query( '//*' ) as $n ) { foreach ( $n->attributes as $attr ) { if ( 'style' === $attr->name || str_starts_with( strtolower( $attr->name ), 'on' ) ) { ++$unsafe; } } }
	foreach ( $x->query( '//*[@aria-describedby or @aria-labelledby]' ) as $n ) { foreach ( [ 'aria-describedby', 'aria-labelledby' ] as $a ) { foreach ( preg_split( '/\s+/', trim( $n->getAttribute( $a ) ), -1, PREG_SPLIT_NO_EMPTY ) as $id ) { if ( 0 === $x->query( '//*[@id="' . $id . '"]' )->length ) { ++$dangling; } } } }
	foreach ( $lx->query( '//label|//p[@class="description ysca-field__hint"]' ) as $n ) { $text = trim( preg_replace( '/\s+/u', ' ', $n->textContent ) ); if ( '' !== $text && '啟用' !== $text && ! str_contains( preg_replace( '/\s+/u', ' ', $d->textContent ), $text ) ) { ++$missing_text; } }
	a11_check( $label . ' fields have connected labels and no dangling aria references', 0 === $unnamed + $dangling );
	a11_check( $label . ' field labels and descriptions remain visible', 0 === $missing_text );
	$missing_explanation = [];
	$visible_text = $d->textContent;
	foreach ( $x->query( '//*[@data-ys-help]' ) as $n ) { $visible_text .= ' ' . $n->getAttribute( 'data-ys-help' ); } // 卡片說明在標題旁的說明鈕。
	$visible_text = preg_replace( '/\s+/u', ' ', $visible_text );
	foreach ( $lx->query( '//p|//small|//h2|//h3|//span[contains(concat(" ",normalize-space(@class)," ")," description ")]' ) as $n ) {
		$expected_text = trim( preg_replace( '/\s+/u', ' ', $n->textContent ) );
		if ( '' !== $expected_text && ! str_contains( $visible_text, $expected_text ) ) { $missing_explanation[] = $expected_text; }
	}
	a11_check( $label . ' all card, section and general explanatory copy stays visible: ' . implode( ' | ', $missing_explanation ), [] === $missing_explanation );

	// 畫面只寫店家看得懂的字；Giveme 文件上的欄位名稱放在 README 的對照表。欄位的 name、id 由上面逐表單的比對看著。重做頁的卡片說明在標題旁的問號裡（data-ys-help）。
	foreach ( [ 'Khamba' => [ $d, $x ], 'legacy' => [ $ld, $lx ] ] as $ui => [ $page_dom, $page_x ] ) {
		$shown = $page_dom->textContent;
		foreach ( $page_x->query( '//@placeholder | //@data-ys-help' ) as $n ) { $shown .= ' ' . $n->value; }
		$jargon = array_filter( [ 'uncode', 'idno', 'API password', '啟用 provider', 'orderCode', 'phone', 'donationCode', 'state=1', 'API log', '加密工具', 'Giveme provider', '簽章使用' ], static fn( string $word ): bool => str_contains( $shown, $word ) );
		a11_check( $label . ' ' . $ui . ' page shows no Giveme field names: ' . implode( ' | ', $jargon ), [] === $jargon );
		$labels = [];
		foreach ( [ 'enabled', 'uncode', 'idno', 'password', 'debug_log' ] as $key ) {
			$labels[ $key ] = str_replace( '（必填）', '', trim( preg_replace( '/\s+/u', ' ', (string) $page_x->evaluate( 'string(//label[@for="ys-ec-giveme-' . $key . '"])' ) ) ) );
		}
		a11_check( $label . ' ' . $ui . ' labels are plain words: ' . implode( ' | ', $labels ), [ 'enabled' => '啟用 Giveme 電子發票', 'uncode' => '統一編號', 'idno' => '帳號', 'password' => 'API 密碼', 'debug_log' => '記錄每次送出與回應' ] === $labels );
		a11_check( $label . ' ' . $ui . ' log switch says when to use it', str_contains( $shown, '平常不用開。查問題時再打開，關閉時只記錄錯誤。' ) );
		a11_check( $label . ' ' . $ui . ' says who issues invoices and where the account comes from', str_contains( $shown, '啟用後，YS CART 的電子發票開立、作廢與查詢都交給 Giveme。' ) && str_contains( $shown, 'Giveme 提供的 API 帳號。' ) && str_contains( $shown, 'Giveme 提供的 API 密碼，儲存後不會再顯示。' ) );
	}
	a11_check( $label . ' zero inline style, event handler, script or hostile image', 0 === $unsafe && 0 === $x->query( '//script|//img[@src="x"]' )->length );
	$tabs = []; foreach ( $x->query( '//*[@data-ys-kh-href]' ) as $n ) { $tabs[] = $n->getAttribute( 'data-ys-kh-href' ); }
	$legacy_tabs = []; foreach ( $lx->query( '//nav//a[starts-with(@href,"#")]' ) as $n ) { $legacy_tabs[] = $n->getAttribute( 'href' ); }
	$targets_exist = true; foreach ( $tabs as $href ) { $targets_exist = $targets_exist && 1 === $x->query( '//*[@id="' . substr( $href, 1 ) . '"]' )->length; }
	a11_check( $label . ' navigation keeps the legacy anchors and valid targets', $tabs === $legacy_tabs && 4 === count( $tabs ) && $targets_exist );
	if ( isset( $case['notice'] ) ) { a11_check( $label . ' PRG notice is preserved and visible', str_contains( $kh['html'], esc_fixture( $case['notice'] ) ) && str_contains( $legacy['html'], esc_fixture( $case['notice'] ) ) ); }
}
function esc_fixture( string $v ): string { return htmlspecialchars( $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
$missing = a11_probe( 'missing-class', $fixture['cases'][0] );
a11_check( 'Missing YSAdminAssets class also keeps exact parent bytes', hash( 'sha256', $old_text( $missing['html'] ) ) === $fixture['cases'][0]['sha256'] && [ false, false, null ] === $missing['predicate_fixture'] );
echo 'A11 ' . $fixture['slug'] . ': PASS=' . $pass . ' FAIL=' . $fail . "\nRAW=" . $run_dir . "\n";
exit( $fail ? 1 : 0 );
