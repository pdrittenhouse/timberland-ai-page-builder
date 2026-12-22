<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database, booted WITHOUT the TAIPB_CONVERSATIONS constant:
 * the settings-page switch is then the only thing that can enable conversations.
 */

use TimberlandAIPageBuilder\ConversationRuntime as Runtime;
use TimberlandAIPageBuilder\ConversationStore as Store;
use TimberlandAIPageBuilder\DraftProposal;
use TimberlandAIPageBuilder\Plugin;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')
    || defined('TAIPB_CONVERSATIONS')) {
    throw new RuntimeException('A synthetic phase1 fixture without the TAIPB_CONVERSATIONS constant is required.');
}

function okSwitch(bool $ok, string $label): void
{
    if (!$ok) {
        throw new LogicException($label);
    }
    echo "OK $label\n";
}
function settingsPage(): string
{
    foreach (['template.php', 'plugin.php', 'screen.php'] as $adminFile) {
        require_once ABSPATH . 'wp-admin/includes/' . $adminFile;
    }
    ob_start();
    include TAIPB_PLUGIN_DIR . 'templates/admin-settings.php';
    return (string) ob_get_clean();
}
/** Whether the conversations checkbox itself (not any other checkbox on the page) renders ticked; null if it is absent. */
function boxTicked(string $page): ?bool
{
    if (1 !== preg_match('/<input id="taipb-conversations"[^>]*>/s', $page, $input)) {
        return null;
    }
    return str_contains($input[0], "checked='checked'");
}
function saveSwitch(string $value): void
{
    // What options.php does with the posted form: the registered sanitize callback, then the option write.
    $stored = get_option('taipb_settings', []);
    update_option('taipb_settings', Plugin::sanitize_settings(['conversations_enabled' => $value] + (is_array($stored) ? $stored : [])));
}

delete_option('taipb_conversation_schema');
wp_clear_scheduled_hook(Runtime::CRON);
$settings = get_option('taipb_settings', []);
unset($settings['conversations_enabled']);
update_option('taipb_settings', $settings);

okSwitch(!Runtime::configured() && !Runtime::enabled(), 'off by default with no constant and no setting');
okSwitch(get_option('taipb_conversation_schema') === false, 'nothing installed while off');
Runtime::boot();
okSwitch(get_option('taipb_conversation_schema') === false && !wp_next_scheduled(Runtime::CRON), 'boot installs nothing while off');
$page = settingsPage();
okSwitch(boxTicked($page) === false && str_contains($page, 'Conversation services are off.'), 'the settings page offers the switch, unchecked');
okSwitch(!str_contains($page, 'defined in'), 'the page is not shown as locked');
try {
    DraftProposal::context(0);
    okSwitch(false, 'drafting is refused while off');
} catch (RuntimeException $e) {
    okSwitch(str_contains($e->getMessage(), 'unavailable'), 'drafting is refused while off');
}

saveSwitch('1');
okSwitch(Runtime::configured() && Runtime::enabled(), 'saving the form with the box ticked enables conversations');
$page = settingsPage();
okSwitch(boxTicked($page) === true, 'the checkbox renders ticked');
Runtime::boot(); // the next request after the save
okSwitch(Store::ready() && (bool) wp_next_scheduled(Runtime::CRON), 'the next request installs the schema and schedules cleanup');
okSwitch(str_contains(settingsPage(), 'Conversation services are on and the storage is ready.'), 'the page reports the storage as ready');
$context = DraftProposal::context(0);
okSwitch($context['target'] === 0, 'a draft context can be built once enabled from the settings page');

// A programmatic save that omits the key keeps the choice.
update_option('taipb_settings', Plugin::sanitize_settings(['conversation_months' => '6'] + get_option('taipb_settings', [])));
okSwitch(Runtime::configured(), 'a save that leaves the key out does not switch it off');

saveSwitch('0');
okSwitch(!Runtime::configured() && !Runtime::enabled() && boxTicked(settingsPage()) === false, 'saving the form with the box cleared disables conversations');
okSwitch(Store::ready(), 'disabling keeps the stored schema and data');
try {
    DraftProposal::context(0);
    okSwitch(false, 'drafting is refused again once disabled');
} catch (RuntimeException $e) {
    okSwitch(true, 'drafting is refused again once disabled');
}

// A user without manage_options cannot reach the settings save (options.php checks the capability); the form value alone is not trusted.
$editor = wp_insert_user(['user_login' => 'switch-editor-' . bin2hex(random_bytes(3)), 'user_pass' => wp_generate_password(), 'role' => 'editor']);
$admin = get_current_user_id();
wp_set_current_user($editor);
okSwitch(!current_user_can('manage_options'), 'an editor lacks manage_options, which options.php requires for this form');
wp_set_current_user($admin);
wp_delete_user($editor);
