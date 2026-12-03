<?php

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The methods 1.1.0 adds to classes apps extend, as the 1.0.2 to 1.1.0
 * upgrade note lists them: visibility, static or not, parameters, and no
 * native return type, so a subclass method of the same name with or without
 * a return type keeps loading where its parameters are compatible.
 */
#[Group('unit')]
class NewMethodSignaturesTest extends TestCase
{
    /** class, method, visibility, static, parameters as the note writes them */
    private const METHODS = [
        ['Taphra\Controller', 'seeOther', 'protected', false, 'string $url'],
        ['Taphra\Controller', 'header', 'protected', false, 'string $name, string $value'],
        ['Taphra\FormRequest', 'attributes', 'public', false, ''],
        ['Taphra\Validator', 'attributes', 'public', false, 'array $names'],
        ['Taphra\Testing\HttpTestCase', 'postRaw', 'public', false, 'string $path, string $body, string $contentType, array $headers = []'],
        ['Taphra\Testing\HttpTestCase', 'sendRaw', 'public', false, 'string $method, string $path, string $body, string $contentType, array $headers = []'],
        ['Taphra\Request', 'rawBody', 'public', true, ''],
        ['Taphra\Router', 'addPackageRoutes', 'public', false, 'string $controllerNamespace, array $routes, array $middleware = []'],
        ['Taphra\Router', 'appRouteBinding', 'public', false, 'string $controller, string $action'],
        ['Taphra\Migration', 'addPath', 'public', true, 'string $name, string $path'],
        ['Taphra\TableBlueprint', 'foreign', 'public', false, "\$columns, \$refTable, \$refColumns = 'id', \$onDelete = 'RESTRICT', \$onUpdate = 'RESTRICT', \$name = null"],
        ['Taphra\TableBlueprint', 'getForeignKeys', 'public', false, ''],
        ['Taphra\FrontController', 'appControllerName', 'public', true, 'string $class'],
        ['Taphra\Http\ControllerDispatchMiddleware', 'withCurrentRequest', 'public', true, 'ServerRequestInterface $request, callable $handle'],
    ];

    /** The parameter list of $m written as in PHP source (short class names). */
    private static function parameters(ReflectionMethod $m): string
    {
        $out = [];
        foreach ($m->getParameters() as $p) {
            $type = $p->getType();
            $text = $type === null ? '' : preg_replace('/^.*\\\\/', '', (string) $type) . ' ';
            $text .= '$' . $p->getName();
            if ($p->isDefaultValueAvailable()) {
                $text .= ' = ' . str_replace(['array (', ')', 'NULL', "\n"], ['[', ']', 'null', ''], var_export($p->getDefaultValue(), true));
            }
            $out[] = $text;
        }
        return implode(', ', $out);
    }

    public function testEachNewMethodHasTheDocumentedSignatureAndNoReturnType(): void
    {
        foreach (self::METHODS as [$class, $method, $visibility, $static, $params]) {
            $m = new ReflectionMethod($class, $method);
            $this->assertSame($class, $m->getDeclaringClass()->getName(), "$class::$method");
            $this->assertSame($visibility, $m->isPublic() ? 'public' : ($m->isProtected() ? 'protected' : 'private'), "$class::$method");
            $this->assertSame($static, $m->isStatic(), "$class::$method static");
            $this->assertSame($params, self::parameters($m), "$class::$method parameters");
            $this->assertFalse($m->hasReturnType(), "$class::$method has no native return type");
        }
    }

    public function testTheUpgradeNoteListsEveryNewMethod(): void
    {
        $note = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/upgrade/1.0.2-1.1.0.md');
        foreach (self::METHODS as [$class, $method, $visibility, $static, $params]) {
            $row = '| `' . $class . '` | `' . $method . '`';
            $this->assertStringContainsString($row, $note, "$class::$method is in the upgrade note");
            $line = substr($note, (int) strpos($note, $row), 400);
            $this->assertStringContainsString('| ' . $visibility . ' | ' . ($static ? 'yes' : 'no') . ' | ' . ($params === '' ? 'none' : '`' . $params . '`') . ' |', strtok($line, "\n"), "$class::$method row");
        }
    }

    public function testSeeOtherAndHeaderAreNotActions(): void
    {
        $controller = new class extends \Taphra\Controller {
            public function seeOther(string $url = ''): string { return 'an action of 1.0.2'; }
        };
        $this->assertFalse(\Taphra\FrontController::isDispatchableAction($controller, 'seeOther'));
        $this->assertFalse(\Taphra\FrontController::isDispatchableAction($controller, 'header'));
    }
}
