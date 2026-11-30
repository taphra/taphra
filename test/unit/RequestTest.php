<?php
use Taphra\Request;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Taphra\Request input accessors.
 *
 * Each test method isolates superglobals and restores them in tearDown.
 */
class RequestTest extends TestCase
{
    private array $savedGet;
    private array $savedPost;

    protected function setUp(): void
    {
        $this->savedGet  = $_GET;
        $this->savedPost = $_POST;
    }

    protected function tearDown(): void
    {
        $_GET  = $this->savedGet;
        $_POST = $this->savedPost;
    }

    // ── input() ──────────────────────────────────────────────────────────────

    public function testInputReturnsPostOverGet(): void
    {
        $_GET['x']  = 'from-get';
        $_POST['x'] = 'from-post';
        $this->assertSame('from-post', Request::input('x'));
    }

    public function testInputFallsBackToGetWhenPostAbsent(): void
    {
        $_GET['x'] = 'from-get';
        unset($_POST['x']);
        $this->assertSame('from-get', Request::input('x'));
    }

    public function testInputReturnsDefaultWhenAbsent(): void
    {
        unset($_GET['missing'], $_POST['missing']);
        $this->assertSame('default', Request::input('missing', 'default'));
    }

    public function testInputReturnsNullDefaultWhenAbsent(): void
    {
        unset($_GET['missing'], $_POST['missing']);
        $this->assertNull(Request::input('missing'));
    }

    // ── fromGet() ────────────────────────────────────────────────────────────

    public function testFromGetReturnsGetValue(): void
    {
        $_GET['q'] = 'search';
        $this->assertSame('search', Request::fromGet('q'));
    }

    public function testFromGetIgnoresPost(): void
    {
        unset($_GET['q']);
        $_POST['q'] = 'post-value';
        $this->assertNull(Request::fromGet('q'));
    }

    public function testFromGetReturnsDefault(): void
    {
        unset($_GET['q']);
        $this->assertSame('fallback', Request::fromGet('q', 'fallback'));
    }

    // ── fromPost() ───────────────────────────────────────────────────────────

    public function testFromPostReturnsPostValue(): void
    {
        $_POST['name'] = 'Alice';
        $this->assertSame('Alice', Request::fromPost('name'));
    }

    public function testFromPostIgnoresGet(): void
    {
        unset($_POST['name']);
        $_GET['name'] = 'from-get';
        $this->assertNull(Request::fromPost('name'));
    }

    public function testFromPostReturnsDefault(): void
    {
        unset($_POST['name']);
        $this->assertSame('guest', Request::fromPost('name', 'guest'));
    }

    // ── int() ────────────────────────────────────────────────────────────────

    public function testIntCastsStringToInt(): void
    {
        $_POST['age'] = '42';
        $this->assertSame(42, Request::int('age'));
    }

    public function testIntReturnsDefaultWhenAbsent(): void
    {
        unset($_GET['age'], $_POST['age']);
        $this->assertSame(0, Request::int('age'));
    }

    public function testIntReturnsCustomDefault(): void
    {
        unset($_GET['page'], $_POST['page']);
        $this->assertSame(1, Request::int('page', 1));
    }

    public function testIntTruncatesFloat(): void
    {
        $_POST['n'] = '3.9';
        $this->assertSame(3, Request::int('n'));
    }

    // ── float() ──────────────────────────────────────────────────────────────

    public function testFloatCastsString(): void
    {
        $_POST['price'] = '9.99';
        $this->assertEqualsWithDelta(9.99, Request::float('price'), 0.001);
    }

    public function testFloatReturnsDefaultWhenAbsent(): void
    {
        unset($_GET['price'], $_POST['price']);
        $this->assertEqualsWithDelta(0.0, Request::float('price'), 0.001);
    }

    // ── str() ────────────────────────────────────────────────────────────────

    public function testStrTrimsWhitespace(): void
    {
        $_POST['name'] = '  Alice  ';
        $this->assertSame('Alice', Request::str('name'));
    }

    public function testStrReturnsDefaultWhenAbsent(): void
    {
        unset($_GET['name'], $_POST['name']);
        $this->assertSame('', Request::str('name'));
    }

    public function testStrReturnsCustomDefault(): void
    {
        unset($_GET['locale'], $_POST['locale']);
        $this->assertSame('en', Request::str('locale', 'en'));
    }

    public function testStrDoesNotHtmlEscape(): void
    {
        $_POST['bio'] = '<b>Hello</b>';
        $this->assertSame('<b>Hello</b>', Request::str('bio'));
    }

    // ── bool() ───────────────────────────────────────────────────────────────

    public function testBoolTrueValues(): void
    {
        foreach (['1', 'true', 'on', 'yes', 'TRUE', 'Yes'] as $v) {
            $_POST['flag'] = $v;
            $this->assertTrue(Request::bool('flag'), "Expected true for '$v'");
        }
    }

    public function testBoolFalseValues(): void
    {
        foreach (['0', 'false', 'off', 'no', '', 'FALSE'] as $v) {
            $_POST['flag'] = $v;
            $this->assertFalse(Request::bool('flag'), "Expected false for '$v'");
        }
    }

    public function testBoolReturnsDefaultWhenAbsent(): void
    {
        unset($_GET['active'], $_POST['active']);
        $this->assertFalse(Request::bool('active'));
        $this->assertTrue(Request::bool('active', true));
    }

    // ── array() ──────────────────────────────────────────────────────────────

    public function testArrayReturnsArrayValue(): void
    {
        $_POST['tags'] = ['php', 'mysql'];
        $this->assertSame(['php', 'mysql'], Request::array('tags'));
    }

    public function testArrayWrapsScalarInArray(): void
    {
        $_POST['tag'] = 'php';
        $this->assertSame(['php'], Request::array('tag'));
    }

    public function testArrayReturnsDefaultWhenAbsent(): void
    {
        unset($_GET['tags'], $_POST['tags']);
        $this->assertSame([], Request::array('tags'));
    }

    public function testArrayReturnsCustomDefault(): void
    {
        unset($_GET['ids'], $_POST['ids']);
        $this->assertSame([1, 2], Request::array('ids', [1, 2]));
    }

    // ── only() ───────────────────────────────────────────────────────────────

    public function testOnlyReturnsRequestedKeys(): void
    {
        $_POST = ['email' => 'a@example.com', 'name' => 'Alice', 'csrf' => 'token123'];
        $result = Request::only(['email', 'name']);
        $this->assertSame(['email' => 'a@example.com', 'name' => 'Alice'], $result);
        $this->assertArrayNotHasKey('csrf', $result);
    }

    public function testOnlyFillsMissingKeysWithNull(): void
    {
        $_POST = ['email' => 'a@example.com'];
        $result = Request::only(['email', 'name']);
        $this->assertSame(['email' => 'a@example.com', 'name' => null], $result);
    }

    public function testOnlyPostWinsOverGet(): void
    {
        $_GET['email']  = 'get@example.com';
        $_POST['email'] = 'post@example.com';
        $result = Request::only(['email']);
        $this->assertSame('post@example.com', $result['email']);
    }

    public function testOnlyReturnsEmptyArrayForEmptyKeys(): void
    {
        $_POST = ['x' => '1'];
        $this->assertSame([], Request::only([]));
    }

    // ── except() ─────────────────────────────────────────────────────────────

    public function testExceptRemovesListedKeys(): void
    {
        $_GET  = [];
        $_POST = ['email' => 'a@example.com', 'name' => 'Alice', '_token' => 'abc', '_method' => 'PUT'];
        $result = Request::except(['_token', '_method']);
        $this->assertSame(['email' => 'a@example.com', 'name' => 'Alice'], $result);
    }

    public function testExceptMergesGetAndPost(): void
    {
        $_GET  = ['page' => '2'];
        $_POST = ['name' => 'Alice'];
        $result = Request::except(['_token']);
        $this->assertArrayHasKey('page', $result);
        $this->assertArrayHasKey('name', $result);
    }

    public function testExceptPostWinsOverGetOnCollision(): void
    {
        $_GET['x']  = 'get';
        $_POST['x'] = 'post';
        $result = Request::except([]);
        $this->assertSame('post', $result['x']);
    }

    public function testExceptReturnsAllWhenNoExclusions(): void
    {
        $_GET  = [];
        $_POST = ['a' => '1', 'b' => '2'];
        $result = Request::except([]);
        $this->assertSame(['a' => '1', 'b' => '2'], $result);
    }

    // ── GET() / POST() raw passthrough ───────────────────────────────────────

    public function testGetReturnsSingleValue(): void
    {
        $_GET['q'] = 'hello';
        $this->assertSame('hello', Request::GET('q'));
    }

    public function testGetReturnsNullForMissingKey(): void
    {
        unset($_GET['missing']);
        $this->assertNull(Request::GET('missing'));
    }

    public function testGetReturnsFullArrayWhenNoArg(): void
    {
        $_GET = ['a' => '1', 'b' => '2'];
        $this->assertSame(['a' => '1', 'b' => '2'], Request::GET());
    }

    public function testPostReturnsSingleValue(): void
    {
        $_POST['name'] = 'Bob';
        $this->assertSame('Bob', Request::POST('name'));
    }

    public function testPostReturnsNullForMissingKey(): void
    {
        unset($_POST['missing']);
        $this->assertNull(Request::POST('missing'));
    }

    public function testPostReturnsFullArrayWhenNoArg(): void
    {
        $_POST = ['x' => '1'];
        $this->assertSame(['x' => '1'], Request::POST());
    }

    public function testGetDoesNotHtmlEscapeValues(): void
    {
        $_GET['html'] = '<script>alert(1)</script>';
        $this->assertSame('<script>alert(1)</script>', Request::GET('html'));
    }

    public function testPostDoesNotHtmlEscapeValues(): void
    {
        $_POST['bio'] = "O'Brien";
        $this->assertSame("O'Brien", Request::POST('bio'));
    }

    // ── Request::from() — source-explicit typed bag ───────────────────────────

    public function testFromGetReturnsRequestBag(): void
    {
        $this->assertInstanceOf(\Taphra\RequestBag::class, Request::from('get'));
    }

    public function testFromPostReturnsRequestBag(): void
    {
        $this->assertInstanceOf(\Taphra\RequestBag::class, Request::from('post'));
    }

    public function testFromInputReturnsRequestBag(): void
    {
        $this->assertInstanceOf(\Taphra\RequestBag::class, Request::from('input'));
    }

    public function testFromThrowsOnInvalidSource(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Request::from('cookie');
    }

    public function testFromGetIntCastsFromGet(): void
    {
        $_GET['page'] = '3';
        $this->assertSame(3, Request::from('get')->int('page'));
    }

    public function testFromGetIntIgnoresPost(): void
    {
        unset($_GET['page']);
        $_POST['page'] = '99';
        $this->assertSame(0, Request::from('get')->int('page'));
    }

    public function testFromGetIntReturnsDefault(): void
    {
        unset($_GET['page']);
        $this->assertSame(1, Request::from('get')->int('page', 1));
    }

    public function testFromPostStrCastsFromPost(): void
    {
        $_POST['name'] = '  Alice  ';
        $this->assertSame('Alice', Request::from('post')->str('name'));
    }

    public function testFromPostStrIgnoresGet(): void
    {
        unset($_POST['name']);
        $_GET['name'] = 'from-get';
        $this->assertSame('', Request::from('post')->str('name'));
    }

    public function testFromPostBoolTrueValue(): void
    {
        $_POST['active'] = '1';
        $this->assertTrue(Request::from('post')->bool('active'));
    }

    public function testFromPostBoolFalseValue(): void
    {
        $_POST['active'] = '0';
        $this->assertFalse(Request::from('post')->bool('active'));
    }

    public function testFromPostBoolReturnsDefault(): void
    {
        unset($_POST['active']);
        $this->assertTrue(Request::from('post')->bool('active', true));
    }

    public function testFromGetFloatCasts(): void
    {
        $_GET['lat'] = '51.509865';
        $this->assertEqualsWithDelta(51.509865, Request::from('get')->float('lat'), 0.000001);
    }

    public function testFromPostArrayReturnsArray(): void
    {
        $_POST['ids'] = ['1', '2', '3'];
        $this->assertSame(['1', '2', '3'], Request::from('post')->array('ids'));
    }

    public function testFromPostArrayWrapsScalar(): void
    {
        $_POST['tag'] = 'php';
        $this->assertSame(['php'], Request::from('post')->array('tag'));
    }

    public function testFromInputPostWinsOverGet(): void
    {
        $_GET['x']  = 'from-get';
        $_POST['x'] = 'from-post';
        $this->assertSame('from-post', Request::from('input')->str('x'));
    }

    public function testFromInputFallsBackToGet(): void
    {
        $_GET['x'] = 'from-get';
        unset($_POST['x']);
        $this->assertSame('from-get', Request::from('input')->str('x'));
    }

    public function testFromGetOnly(): void
    {
        $_GET = ['email' => 'a@example.com', 'csrf' => 'token'];
        $result = Request::from('get')->only(['email']);
        $this->assertSame(['email' => 'a@example.com'], $result);
        $this->assertArrayNotHasKey('csrf', $result);
    }

    public function testFromPostExcept(): void
    {
        $_POST = ['email' => 'a@example.com', 'name' => 'Alice', '_token' => 'abc'];
        $result = Request::from('post')->except(['_token']);
        $this->assertSame(['email' => 'a@example.com', 'name' => 'Alice'], $result);
    }

    public function testFromGetRawGet(): void
    {
        $_GET['q'] = '<b>hello</b>';
        $this->assertSame('<b>hello</b>', Request::from('get')->get('q'));
    }

    public function testFromCaseInsensitiveSource(): void
    {
        $_GET['n'] = '7';
        $this->assertSame(7, Request::from('GET')->int('n'));
        $this->assertSame(7, Request::from('Get')->int('n'));
    }
}
