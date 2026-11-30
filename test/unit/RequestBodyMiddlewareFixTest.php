<?php

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Taphra\Http\RequestBodyMiddleware;

class RequestBodyFixHandler implements RequestHandlerInterface
{
    public ?ServerRequestInterface $request = null;
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->request = $request;
        return new Response(200);
    }
}

/**
 * A scalar JSON body made withParsedBody() throw (a 500), and a multipart
 * request got the raw $_FILES arrays as its uploaded files instead of
 * UploadedFileInterface objects.
 */
class RequestBodyMiddlewareFixTest extends TestCase
{
    public function testAScalarJsonBodyIsLeftUnparsed(): void
    {
        foreach (['5', '"text"', 'true'] as $body) {
            $handler  = new RequestBodyFixHandler();
            $response = (new RequestBodyMiddleware())->process(
                new ServerRequest('POST', '/api/items', ['Content-Type' => 'application/json'], $body),
                $handler
            );
            $this->assertSame(200, $response->getStatusCode(), $body);
            $this->assertNull($handler->request->getParsedBody(), $body);
        }
    }

    public function testMultipartFilesBecomeUploadedFileObjectsNestedOnesIncluded(): void
    {
        $savedFiles = $_FILES;
        $savedPost  = $_POST;
        try {
            $_POST  = ['title' => 'Holiday'];
            $_FILES = [
                'avatar' => ['name' => 'me.php', 'type' => 'text/plain', 'tmp_name' => __FILE__, 'error' => UPLOAD_ERR_OK, 'size' => filesize(__FILE__)],
                'photos' => [
                    'name'     => ['a.jpg', 'b.jpg'],
                    'type'     => ['image/jpeg', 'image/jpeg'],
                    'tmp_name' => ['', ''],
                    'error'    => [UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_FILE],
                    'size'     => [0, 0],
                ],
                'doc' => [
                    'name'     => ['draft' => ['v1' => 'v1.txt']],
                    'type'     => ['draft' => ['v1' => 'text/plain']],
                    'tmp_name' => ['draft' => ['v1' => '']],
                    'error'    => ['draft' => ['v1' => UPLOAD_ERR_NO_FILE]],
                    'size'     => ['draft' => ['v1' => 0]],
                ],
            ];
            $handler = new RequestBodyFixHandler();
            (new RequestBodyMiddleware())->process(
                new ServerRequest('POST', '/upload', ['Content-Type' => 'multipart/form-data; boundary=x']),
                $handler
            );
        } finally {
            $_FILES = $savedFiles;
            $_POST  = $savedPost;
        }

        $this->assertSame(['title' => 'Holiday'], $handler->request->getParsedBody());
        $files = $handler->request->getUploadedFiles();
        $this->assertInstanceOf(UploadedFileInterface::class, $files['avatar']);
        $this->assertSame('me.php', $files['avatar']->getClientFilename());
        $this->assertSame(filesize(__FILE__), $files['avatar']->getSize());
        $this->assertCount(2, $files['photos']);
        $this->assertInstanceOf(UploadedFileInterface::class, $files['photos'][1]);
        $this->assertSame('b.jpg', $files['photos'][1]->getClientFilename());
        $this->assertSame(UPLOAD_ERR_NO_FILE, $files['photos'][1]->getError());
        $this->assertInstanceOf(UploadedFileInterface::class, $files['doc']['draft']['v1']);
        $this->assertSame('v1.txt', $files['doc']['draft']['v1']->getClientFilename());
    }
}
