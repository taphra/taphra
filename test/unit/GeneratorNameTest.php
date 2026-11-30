<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Taphra\Console\GeneratorInput;

/**
 * make:* generators write the given name into PHP source and file paths:
 * anything but a plain identifier is refused before a file is written.
 */
class GeneratorNameTest extends TestCase
{
    /** @return array<string, array{0: class-string}> */
    public static function classNameGenerators(): array
    {
        $out = [];
        foreach (['ApiResource', 'Command', 'Console', 'Controller', 'Crud', 'Datastore', 'Factory', 'Handler',
                  'Helper', 'Middleware', 'Model', 'Policy', 'Provider', 'Seeder', 'Test', 'Tool'] as $g) {
            $out[$g] = ['Taphra\\Console\\Commands\\Make' . $g . 'Command'];
        }
        return $out;
    }

    /** @return list<string> */
    private static function badNames(): array
    {
        return [
            '../../Evil',
            'Evil/Path',
            'Evil\\Ns',
            "Post{}\nsystem('id');//",
            'Post"',
            "Post'",
            'Post Name',
            '1Post',
            '',
            'Post.php',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('classNameGenerators')]
    public function testGeneratorsRefuseNamesThatAreNotClassNames(string $class): void
    {
        foreach (self::badNames() as $bad) {
            $before = $this->snapshot();
            $tester = new CommandTester(new $class());
            $code   = $tester->execute(['name' => $bad]);
            $this->assertSame(Command::INVALID, $code, "$class accepted " . json_encode($bad));
            $this->assertStringContainsString('Invalid name', $tester->getDisplay());
            $this->assertSame($before, $this->snapshot(), "$class wrote a file for " . json_encode($bad));
        }
    }

    public function testPromptRefusesPaths(): void
    {
        foreach (['../evil', 'a/b', '..', 'x.prompt', "a'b", ''] as $bad) {
            $tester = new CommandTester(new \Taphra\Console\Commands\MakePromptCommand());
            $this->assertSame(Command::INVALID, $tester->execute(['name' => $bad]), json_encode($bad));
        }
    }

    public function testOptionsWrittenIntoCodeAreChecked(): void
    {
        $t = new CommandTester(new \Taphra\Console\Commands\MakeCrudCommand());
        $this->assertSame(Command::INVALID, $t->execute(['name' => 'Post', '--table' => "posts'; DROP"]));

        $t = new CommandTester(new \Taphra\Console\Commands\MakeDatastoreCommand());
        $this->assertSame(Command::INVALID, $t->execute(['name' => 'Post', '--table' => 'a b']));
        $t = new CommandTester(new \Taphra\Console\Commands\MakeDatastoreCommand());
        $this->assertSame(Command::INVALID, $t->execute(['name' => 'Post', '--connection' => "x'.system('id').'"]));

        $t = new CommandTester(new \Taphra\Console\Commands\MakeApiResourceCommand());
        $this->assertSame(Command::INVALID, $t->execute(['name' => 'Post', '--prefix' => "/api'"]));
    }

    public function testValidValues(): void
    {
        foreach (['Post', 'BlogPost', 'Admin_Report', 'V2'] as $ok) {
            $this->assertTrue(GeneratorInput::isClassName($ok), $ok);
        }
        foreach (['summarise-article', 'welcome_email', 'Report2'] as $ok) {
            $this->assertTrue(GeneratorInput::isSlug($ok), $ok);
        }
        $this->assertTrue(GeneratorInput::isTable('blog.posts'));
        $this->assertTrue(GeneratorInput::isConnection('app_master'));
        $this->assertTrue(GeneratorInput::isRoutePrefix(''));
        $this->assertTrue(GeneratorInput::isRoutePrefix('/api/v1'));
    }

    public function testMigrationDescriptionIsSlugified(): void
    {
        $m = (new ReflectionClass(\Taphra\Migration::class))->newInstanceWithoutConstructor();
        $args = new ReflectionProperty(\Taphra\Migration::class, 'args');
        $build = new ReflectionMethod(\Taphra\Migration::class, 'buildFilenameDescription');

        $cases = [
            [['create', 'create', 'users', 'table'], 'CreateUsersTable'],
            [['create', '../../../tmp/evil'], 'TmpEvil'],
            [['create', "x'; system('id'); //"], 'XSystemId'],
            [['create', 'add_index-to posts'], 'AddIndexToPosts'],
            [['create', '../..'], 'NoDescription'],
        ];
        foreach ($cases as [$in, $expected]) {
            $args->setValue($m, $in);
            $this->assertSame($expected, $build->invoke($m));
        }
    }

    private function snapshot(): array
    {
        $root = defined('APP_PATH') ? APP_PATH : sys_get_temp_dir();
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (strpos((string) $f, DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR) === false) {
                $files[] = (string) $f;
            }
        }
        sort($files);
        return $files;
    }
}
