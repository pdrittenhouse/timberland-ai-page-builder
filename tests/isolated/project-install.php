<?php
$_SERVER['HTTP_HOST'] = parse_url(getenv('FIXTURE_BASE'), PHP_URL_HOST) . ':' . parse_url(getenv('FIXTURE_BASE'), PHP_URL_PORT);
require '/web/wp-load.php';
$project = json_decode(file_get_contents('/web/project-runtime.json'), true, 512, JSON_THROW_ON_ERROR); // runner-generated project descriptor runtime view; no theme name is assumed
if (DB_HOST !== 'db' || DB_NAME !== 'phase2_test' || !defined('TAIPB_DISPOSABLE_JOB') || get_option('taipb_disposable_job') !== TAIPB_DISPOSABLE_JOB) { throw new RuntimeException('Wrong disposable project identity.'); }
wp_set_current_user(1);
function project_check(bool $ok, string $label): void { if (!$ok) { fwrite(STDERR, 'ASSERTION_FAILED:' . $label . PHP_EOL); throw new RuntimeException($label); } echo 'PASS: ' . $label . PHP_EOL; }
if (getenv('PROJECT_SEED') !== '1') {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $installed_plugins = array_keys(get_plugins());
    $to_activate = [];
    foreach (array_merge($project['plugins'], ['timberland-ai-page-builder']) as $slug) {
        $main = array_values(array_filter($installed_plugins, static fn($file) => str_starts_with($file, $slug . '/')));
        project_check(count($main) >= 1, 'project plugin ' . $slug . ' is installed');
        $to_activate[] = in_array($slug . '/' . $slug . '.php', $main, true) ? $slug . '/' . $slug . '.php' : $main[0];
    }
    foreach ($to_activate as $plugin) {
        $result = activate_plugin($plugin);
        project_check(!is_wp_error($result), 'activate copied plugin ' . $plugin);
    }
    update_option('theme_mods_' . $project['child'], ['nav_menu_locations' => []]);
    switch_theme($project['child']);
    update_option('taipb_settings', ['context_mode' => 'tools', 'expect_post_publish_checks' => true, 'token_budget' => 24000]);
    echo "PASS: copied project selected for fresh-process bootstrap\n";
    return;
}
$fixtureLoader=require TAIPB_PLUGIN_DIR.'vendor/autoload.php';$fixtureLoader->addPsr4('TimberlandAIPageBuilder\\Tests\\',TAIPB_PLUGIN_DIR.'tests/');
project_check(get_stylesheet() === $project['child'] && get_template() === $project['parent'], 'actual child-parent relationship');
$frameworkSource=(new ReflectionClass('Timberland\\Framework\\Framework'))->getFileName();$installed=defined('TAIPB_TEST_INSTALLED_PACKAGE')&&TAIPB_TEST_INSTALLED_PACKAGE;$frameworkDirectory=get_template_directory().'/'.$project['vendor_path'];
project_check(class_exists('Timberland\\Framework\\Framework')&&($installed?(!is_link($frameworkDirectory)&&str_starts_with($frameworkSource,$frameworkDirectory.'/src/')):str_starts_with($frameworkSource,'/framework/')), $installed?'framework is actual physical vendored package':'framework is private copied candidate');
project_check(class_exists('Timber\\Timber') && function_exists('acf_get_field_groups'), 'real Timber and ACF runtime loaded');
require_once '/plugin/tests/isolated/project-template-contract.php';
$expected_image_template = taipb_project_image_template($project, '/web', $installed ? $frameworkDirectory : '/framework');
// Configure source-declared scalar option defaults, never values exported from a site DB.
foreach (acf_get_field_groups() as $group) {
    if (!str_starts_with($group['title'], 'Settings:')) { continue; }
    foreach ((array) acf_get_fields($group['key']) as $field) {
        if (!empty($field['name']) && array_key_exists('default_value', $field) && is_scalar($field['default_value'])
            && !in_array($field['type'], ['clone', 'group', 'repeater', 'flexible_content', 'tab', 'message', 'accordion'], true)) {
            update_field($field['key'], $field['default_value'], 'option');
        }
    }
}
update_option('blogdescription', 'Synthetic isolated project acceptance');
$manifest = TimberlandAIPageBuilder\Plugin::get_manifest_store()->regenerate();
foreach (['acf/section', 'acf/row', 'acf/column', 'acf/image'] as $name) { project_check(isset($manifest['blocks'][$name]) && WP_Block_Type_Registry::get_instance()->is_registered($name), 'actual registration and fields ' . $name); }
require_once ABSPATH . 'wp-admin/includes/image.php';
$upload = wp_upload_bits('fixture.png', null, file_get_contents('/plugin/tests/Fixture/media/fixture.png'));
project_check(empty($upload['error']), 'synthetic asset only in disposable uploads');
$attachment = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Synthetic project image', 'post_status' => 'inherit'], $upload['file']);
foreach (['fixture.webp', 'fixture-32x24.png', 'fixture-32x24.webp'] as $file) { copy('/plugin/tests/Fixture/media/' . $file, dirname($upload['file']) . '/' . $file); }
wp_update_attachment_metadata($attachment, ['width' => 64, 'height' => 48, 'file' => _wp_relative_upload_path($upload['file']),
    'sizes' => ['fixture-small' => ['file' => 'fixture-32x24.png', 'width' => 32, 'height' => 24, 'mime-type' => 'image/png']]]);
update_post_meta($attachment, '_wp_attachment_image_alt', 'Synthetic acceptance image');
$image = ['block' => 'acf/image', 'data' => ['image_image_type' => 'file', 'image_image' => $attachment,
    'image_size' => 'full', 'image_variant' => 'picture', 'alt_text' => 'Synthetic acceptance image']];
$column = ['block' => 'acf/column', 'data' => ['col_width' => 1, 'col_width_0_breakpoint' => 'lg', 'col_width_0_width' => '12'], 'children' => [$image]];
$row = ['block' => 'acf/row', 'children' => [$column]];
$tree = ['blocks' => [['block' => 'acf/section', 'children' => [$row]]]];
$raw = (new TimberlandAIPageBuilder\MarkupAssembler($manifest))->assemble($tree);
$plan = ['sections' => [['intent' => 'Single real component', 'structure' => [['image_ids' => [$attachment], 'images' => 1]]]]];
$pages = [];
foreach (['structured', 'direct'] as $mode) {
    $id = wp_insert_post(['post_type' => 'page', 'post_status' => $mode === 'structured' ? 'draft' : 'private', 'post_title' => 'Isolated ' . $mode . ' acceptance', 'post_author' => 1]);
    if ($mode === 'structured') {
        $request = new WP_REST_Request('POST', '/taipb/v1/assemble');
        foreach (['block_tree' => $tree, 'post_id' => $id, 'decomposition' => $plan] as $key => $value) { $request->set_param($key, $value); }
        $result = (new TimberlandAIPageBuilder\RestController())->handle_assemble($request);
        if (is_wp_error($result)) { fwrite(STDERR, $result->get_error_code() . ': ' . $result->get_error_message() . PHP_EOL); }
        project_check($result instanceof WP_REST_Response, 'actual structured service response');
        $data = $result->get_data();
    } else {
        $client = new TimberlandAIPageBuilder\Tests\Fixture\FakeLLMClient([[
            ['name' => 'get_block_fields', 'input' => ['slugs' => ['section', 'row', 'column', 'image']]],
        ], $raw]);
        $generator = new TimberlandAIPageBuilder\MarkupGenerator(TimberlandAIPageBuilder\Plugin::get_manifest_store(), new TimberlandAIPageBuilder\Tests\Fixture\FakeRateLimiter(), static fn($model) => $client);
        $data = $generator->generate('Synthetic component acceptance', 'page', $id, [], null, $plan);
    }
    file_put_contents('/web/' . $mode . '-validation.json', json_encode($data));
    project_check(($data['validation']['valid'] ?? false) && !empty($data['generation']['id']), $mode . ' actual validation and receipt');
    project_check(!get_post_meta($id, TimberlandAIPageBuilder\CheckQueue::GENERATED_META, true), $mode . ' not enrolled before save');
    wp_update_post(wp_slash(['ID' => $id, 'post_content' => $data['markup']]));
    project_check((bool) get_post_meta($id, TimberlandAIPageBuilder\CheckQueue::GENERATED_META, true), $mode . ' actual saved fragment enrolled');
    $pages[$mode] = $id;
}
$editor = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Editor acceptance', 'post_author' => 1]);
update_option('phase2_editor_page', $editor);
$session = WP_Session_Tokens::get_instance(1)->create(time() + 3600);
$cookies = [
    ['name' => AUTH_COOKIE, 'value' => wp_generate_auth_cookie(1, time() + 3600, 'auth', $session), 'domain' => '127.0.0.1', 'path' => '/wp-admin', 'httpOnly' => true, 'secure' => false, 'sameSite' => 'Lax'],
    ['name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie(1, time() + 3600, 'logged_in', $session), 'domain' => '127.0.0.1', 'path' => '/', 'httpOnly' => true, 'secure' => false, 'sameSite' => 'Lax'],
];
$password = WP_Application_Passwords::create_new_application_password(1, ['name' => 'isolated-project-verifier'])[0];
file_put_contents('/web/browser-fixture.json', json_encode(['expected_image_template' => $expected_image_template, 'pages' => $pages, 'attachment' => $attachment, 'tree' => $tree, 'plan' => $plan, 'editor' => $editor, 'user' => 'fixture-admin', 'password' => $password, 'cookies' => $cookies]));
echo 'CATALOGUE:' . json_encode(['blocks' => count($manifest['blocks']), 'parent' => get_template(), 'child' => get_stylesheet(), 'acf' => ACF_VERSION]) . PHP_EOL;
