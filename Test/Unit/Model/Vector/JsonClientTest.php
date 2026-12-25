<?php
declare(strict_types=1);

namespace Genaker\PgSearch\Test\Unit\Model\Vector;

use Genaker\PgSearch\Model\Vector\JsonClient;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JsonClientTest extends TestCase
{
    private function client(Curl $curl): JsonClient
    {
        $factory = $this->createStub(CurlFactory::class);
        $factory->method('create')->willReturn($curl);
        return new JsonClient($factory);
    }

    public function testRequestAndAnswer(): void
    {
        $curl = $this->createMock(Curl::class);
        $curl->expects(self::once())->method('setTimeout')->with(3);
        $curl->expects(self::once())->method('setHeaders')->with(['x-key' => 'k', 'Content-Type' => 'application/json']);
        $curl->expects(self::once())->method('post')->with('https://ai.test/embed', '{"text":"куртка"}');
        $curl->method('getStatus')->willReturn(200);
        $curl->method('getBody')->willReturn('{"values":[1]}');
        self::assertSame(['values' => [1]], $this->client($curl)->post('https://ai.test/embed', ['x-key' => 'k'], ['text' => 'куртка'], 3));
    }

    #[DataProvider('failures')]
    public function testFailureSaysWhyWithoutTheKey(int $status, string $body, string $reason): void
    {
        $curl = $this->createStub(Curl::class);
        $curl->method('getStatus')->willReturn($status);
        $curl->method('getBody')->willReturn($body);
        try {
            $this->client($curl)->post('https://ai.test', ['x-key' => 'secret-key'], [], 3);
            self::fail('It must be an error.');
        } catch (LocalizedException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
            self::assertStringNotContainsString('secret-key', $e->getMessage());
        }
    }

    public static function failures(): array
    {
        return [
            [429, '{"error":{"message":"quota exceeded"}}', 'status 429: quota exceeded'],
            [502, '<html>Bad gateway</html>', 'status 502: no explanation'],
            [200, 'not json', 'status 200'],
        ];
    }
}
