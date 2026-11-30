<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Taphra\Config;
use Taphra\ConfigManager;

/**
 * How config files in app/Config/ are found and read.
 *
 * The test app has an ai.yml with no AiConfigManager class next to it, and an
 * app.yml whose email settings sit under the all: section. A fresh app has no
 * ConfigManager classes at all, so every file must load without one.
 */
#[Group('unit')]
class ConfigLoadingTest extends TestCase
{
    public function testFileWithoutItsOwnClassGetsAPlainManager(): void
    {
        $this->assertFalse(class_exists('AiConfigManager'), 'the test app must not ship an AiConfigManager');

        $manager = getInstance()->getConfigManager('ai');

        $this->assertInstanceOf(ConfigManager::class, $manager);
        $this->assertSame($manager, getInstance()->getConfigManager('Ai'), 'one manager per file');
    }

    public function testKeyWithoutDotReturnsTheWholeFile(): void
    {
        $ai = Config::get('ai');

        $this->assertIsArray($ai);
        $this->assertSame('anthropic', $ai['default_provider']);
        $this->assertArrayHasKey('openai', $ai['providers']);
    }

    public function testDotKeyIntoAFileWithoutClassStillWorks(): void
    {
        $this->assertSame('gpt-4o', Config::get('ai.providers.openai.model'));
    }

    public function testMissingFileGivesTheDefault(): void
    {
        $this->assertSame('fallback', Config::get('no_such_config_file.some.key', 'fallback'));
        $this->assertSame('fallback', Config::get('no_such_config_file', 'fallback'));
        $this->assertSame([], ConfigManager::forFile('no_such_config_file')->all());
    }

    public function testSectionedFileReturnsNestedSubTrees(): void
    {
        $email = Config::get('app.email');

        $this->assertIsArray($email);
        $this->assertSame('smtp', $email['transport']);
        $this->assertIsArray($email['smtp'], 'nested keys must stay nested, not flattened to "smtp.host"');
        $this->assertSame('smtp.example.com', $email['smtp']['host']);
        $this->assertArrayNotHasKey('smtp.host', $email);
    }

    public function testWholeSectionedFileIsTheMergedModeView(): void
    {
        $app = Config::get('app');

        $this->assertIsArray($app);
        $this->assertArrayNotHasKey('all', $app);
        $this->assertSame(Config::get('app.default_controller'), $app['default_controller']);
    }

    public function testLegacyModeAndAppNameKeys(): void
    {
        $this->assertSame(getMode(), Config::get('mode'));
        $this->assertSame('yourappname', Config::get('app_name'));
    }

    public function testEmailReadsSmtpSettingsFromAppYml(): void
    {
        // Used to throw "SMTP needs parameters provided" because app.email came
        // back with flattened "smtp.host" keys.
        $email = new \Taphra\Email();

        $this->assertSame('smtp.example.com', $email->getMailer()->Host);
    }

    public function testSettingANestedKeyKeepsItsYamlSiblings(): void
    {
        // app.yml splits into all:/dev:/prod:. Setting app.session.timeout
        // used to make app.session return only ['timeout' => ...].
        $saved = Config::get('app.session');
        try {
            Config::set('app.session.timeout', 99);
            $session = Config::get('app.session');
            $this->assertSame(99, $session['timeout']);
            $this->assertSame($saved['method'], $session['method']);
            $this->assertSame(99, Config::get('app.session.timeout'));

            // Replacing the parent drops the old leaf.
            Config::set('app.session', ['method' => 'file']);
            $this->assertSame(['method' => 'file'], Config::get('app.session'));
            $this->assertNull(Config::get('app.session.timeout', null));
        } finally {
            Config::set('app.session', $saved);
        }
        $this->assertSame($saved, Config::get('app.session'));
    }
}
