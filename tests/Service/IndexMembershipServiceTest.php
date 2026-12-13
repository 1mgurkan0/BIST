<?php

namespace App\Tests\Service;

use App\Service\IndexMembershipService;
use App\Service\MarketCacheService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class IndexMembershipServiceTest extends TestCase
{
    private function response(int $count): MockResponse
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $name = sprintf('S%03d', $i);
            $rows[] = ['s' => 'BIST:' . $name, 'd' => [$name]];
        }

        return new MockResponse(json_encode(['totalCount' => $count, 'data' => $rows]));
    }

    public function testFetchAllReturnsThreeIndices(): void
    {
        $http = new MockHttpClient([$this->response(30), $this->response(50), $this->response(100)]);
        $service = new IndexMembershipService($http, $this->createStub(MarketCacheService::class));

        $result = $service->fetchAll();

        self::assertCount(30, $result['bist30']);
        self::assertCount(50, $result['bist50']);
        self::assertCount(100, $result['bist100']);
    }

    public function testImplausibleCountIsRejected(): void
    {
        $http = new MockHttpClient([$this->response(5)]);
        $service = new IndexMembershipService($http, $this->createStub(MarketCacheService::class));

        $this->expectException(\RuntimeException::class);
        $service->fetchAll();
    }

    public function testReadReturnsNullWhenFileIsMissing(): void
    {
        $cache = $this->createStub(MarketCacheService::class);
        $cache->method('readFrom')->willReturn([]);
        $service = new IndexMembershipService(new MockHttpClient([]), $cache);

        self::assertNull($service->read());
    }

    public function testReadReturnsNullWhenOneIndexIsEmpty(): void
    {
        $cache = $this->createStub(MarketCacheService::class);
        $cache->method('readFrom')->willReturn(['data' => [
            'bist30' => ['AKBNK'],
            'bist50' => [],
            'bist100' => ['AKBNK'],
        ]]);
        $service = new IndexMembershipService(new MockHttpClient([]), $cache);

        self::assertNull($service->read());
    }

    public function testReadReturnsStoredMemberships(): void
    {
        $stored = ['bist30' => ['AKBNK'], 'bist50' => ['AKBNK', 'GARAN'], 'bist100' => ['AKBNK', 'GARAN', 'THYAO']];
        $cache = $this->createStub(MarketCacheService::class);
        $cache->method('readFrom')->willReturn(['data' => $stored]);
        $service = new IndexMembershipService(new MockHttpClient([]), $cache);

        self::assertSame($stored, $service->read());
    }

    public function testSaveWritesToTheMembershipFile(): void
    {
        $data = ['bist30' => ['AKBNK'], 'bist50' => ['AKBNK'], 'bist100' => ['AKBNK']];
        $cache = $this->createMock(MarketCacheService::class);
        $cache->expects(self::once())->method('writeAtomicTo')->with('index_membership.json', $data);
        $service = new IndexMembershipService(new MockHttpClient([]), $cache);

        $service->save($data);
    }
}