<?php
namespace TimberlandAIPageBuilder\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimberlandAIPageBuilder\Verification\ProjectMeasurement;
use TimberlandAIPageBuilder\VerificationInputAdapter;

final class ProjectFingerprintTest extends TestCase
{
    private string $root;
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/project-measurement-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        foreach (['code', 'assets', 'media', 'reference'] as $name) { mkdir($this->root . '/' . $name); file_put_contents($this->root . '/' . $name . '/item', 'fixture-' . $name); }
    }
    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) { is_link($file->getPathname()) || $file->isFile() ? unlink($file->getPathname()) : rmdir($file->getPathname()); }
        rmdir($this->root);
    }
    private function physical_mtime(string $file): int
    {
        // Patchwork's stream wrapper adds one second to stat() to invalidate transformed
        // PHP. Restore the real filesystem time, rather than applying that synthetic offset.
        $read = static function () use ($file): int { clearstatcache(true, $file); return filemtime($file); };
        return class_exists('Patchwork\\CodeManipulation\\Stream', false)
            ? \Patchwork\CodeManipulation\Stream::bypass($read) : $read();
    }
    private function profile(): array
    {
        return ['version' => 1, 'job_id' => 'p2-123456abcdef', 'roots' => ['job' => $this->root],
            'source' => [['root' => 'job', 'path' => 'code']], 'build' => [['root' => 'job', 'path' => 'assets']],
            'media' => [['root' => 'job', 'path' => 'media']], 'reference' => [['root' => 'job', 'path' => 'reference']]];
    }
    public function test_every_resource_category_binds_actual_bytes_and_not_just_mtime(): void
    {
        foreach (['source' => 'code', 'build' => 'assets', 'media' => 'media', 'reference' => 'reference'] as $category => $dir) {
            $collector = new ProjectMeasurement($this->profile());
            $before = $collector->measureFiles(); $file = $this->root . '/' . $dir . '/item'; $original = file_get_contents($file); $mtime = $this->physical_mtime($file);
            file_put_contents($file, str_repeat('x', strlen($original))); touch($file, $mtime);
            $after = $collector->measureFiles();
            self::assertNotSame($before['inputs'][$category], $after['inputs'][$category]);
            file_put_contents($file, $original); touch($file, $mtime);
            self::assertSame($before, $collector->measureFiles());
        }
    }
    public function test_mtime_only_changes_are_bound_because_template_and_asset_selection_use_them(): void
    {
        $collector = new ProjectMeasurement($this->profile());
        $file = $this->root . '/code/item'; $mtime = $this->physical_mtime($file);
        $before = $collector->measureFiles();
        touch($file, $mtime + 10);
        self::assertNotSame($before['inputs']['source'], $collector->measureFiles()['inputs']['source']);
        touch($file, $mtime);
        self::assertSame($before, $collector->measureFiles());
    }
    public function test_empty_wordpress_root_excludes_uploads_from_source_but_measures_media(): void
    {
        mkdir($this->root . '/wp-content/uploads', 0777, true);
        $file = $this->root . '/wp-content/uploads/item'; file_put_contents($file, 'media');
        $profile = $this->profile(); $profile['roots']['wordpress'] = $this->root;
        $profile['source'] = [['root'=>'wordpress', 'path'=>'']];
        $profile['media'] = [['root'=>'wordpress', 'path'=>'wp-content/uploads']];
        $collector = new ProjectMeasurement($profile); $before = $collector->measureFiles();
        file_put_contents($file, 'other'); $after = $collector->measureFiles();
        self::assertSame($before['inputs']['source'], $after['inputs']['source']);
        self::assertNotSame($before['inputs']['media'], $after['inputs']['media']);
    }

    public function test_added_deleted_and_renamed_resources_are_measured(): void
    {
        $collector = new ProjectMeasurement($this->profile()); $before = $collector->measureFiles();
        file_put_contents($this->root . '/code/new.php', '<?php // new');
        self::assertNotSame($before['inputs']['source'], $collector->measureFiles()['inputs']['source']);
        unlink($this->root . '/code/new.php'); rename($this->root . '/code/item', $this->root . '/code/renamed');
        self::assertNotSame($before['inputs']['source'], $collector->measureFiles()['inputs']['source']);
    }
    public function test_optional_absence_is_a_real_state_and_required_absence_refuses(): void
    {
        $profile = $this->profile(); $profile['build'][] = ['root' => 'job', 'path' => 'missing', 'optional' => true];
        $collector = new ProjectMeasurement($profile); $before = $collector->measureFiles();
        mkdir($this->root . '/missing'); self::assertNotSame($before['inputs']['build'], $collector->measureFiles()['inputs']['build']);
        rmdir($this->root . '/missing'); $profile['build'][1]['optional'] = false;
        $this->expectException(\RuntimeException::class); (new ProjectMeasurement($profile))->measureFiles();
    }
    public function test_outside_symlink_and_parent_traversal_refuse(): void
    {
        symlink('/etc', $this->root . '/code/escape');
        try { (new ProjectMeasurement($this->profile()))->measureFiles(); self::fail('Outside link was accepted'); } catch (\RuntimeException $error) { self::assertSame('Unclosed measured symlink.', $error->getMessage()); }
        unlink($this->root . '/code/escape'); $profile = $this->profile(); $profile['source'][0]['path'] = '../other';
        $this->expectException(\RuntimeException::class); (new ProjectMeasurement($profile))->measureFiles();
    }
    public function test_signed_measurement_is_nonce_job_profile_and_time_bound(): void
    {
        $keypair = sodium_crypto_sign_seed_keypair(str_repeat('a', 32)); $public = bin2hex(sodium_crypto_sign_publickey($keypair));
        $record = ['job_id' => 'p2-123456abcdef', 'profile_sha256' => str_repeat('b', 64), 'challenge' => str_repeat('c', 64), 'issued_at' => 1000,
            'measurement' => ['algorithm' => 'project-measurement-1', 'inputs' => array_fill_keys(['source', 'build', 'configuration', 'media', 'reference'], hash('sha256', 'synthetic measured fixture'))]];
        $envelope = ['record' => $record, 'signature' => bin2hex(sodium_crypto_sign_detached(ProjectMeasurement::encode($record), sodium_crypto_sign_secretkey($keypair)))];
        self::assertSame($record['measurement']['inputs'], VerificationInputAdapter::verify($envelope, $record['challenge'], $public, $record['job_id'], $record['profile_sha256'], 1001));
        foreach (['nonce', 'job', 'profile', 'time', 'signature', 'data'] as $case) {
            $copy = $envelope; $nonce = $record['challenge']; $job = $record['job_id']; $profile = $record['profile_sha256']; $now = 1001;
            if ($case === 'nonce') { $nonce = str_repeat('d', 64); }
            if ($case === 'job') { $job = 'p2-000000000000'; }
            if ($case === 'profile') { $profile = str_repeat('d', 64); }
            if ($case === 'time') { $now = 1200; }
            if ($case === 'signature') { $copy['signature'] = str_repeat('0', 128); }
            if ($case === 'data') { $copy['record']['measurement']['inputs']['source'] = str_repeat('0', 64); }
            try { VerificationInputAdapter::verify($copy, $nonce, $public, $job, $profile, $now); self::fail('Invalid measurement accepted: ' . $case); }
            catch (\RuntimeException $error) { self::assertSame('Untrusted, expired or replayed project measurement.', $error->getMessage()); }
        }
    }
}
