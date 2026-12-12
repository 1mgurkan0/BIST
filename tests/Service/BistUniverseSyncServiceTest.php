<?php

namespace App\Tests\Service;

use App\Entity\BistSymbol;
use App\Repository\BistSymbolRepository;
use App\Service\BistUniverseSyncService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class BistUniverseSyncServiceTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-12 10:00:00');
    }

    /**
     * @param array<string, BistSymbol> $existing
     */
    private function service(array $existing, ?EntityManagerInterface $em = null): BistUniverseSyncService
    {
        $repository = $this->createStub(BistSymbolRepository::class);
        $repository->method('findAllIndexedBySymbol')->willReturn($existing);

        return new BistUniverseSyncService(
            $this->createStub(HttpClientInterface::class),
            $repository,
            $em ?? $this->createStub(EntityManagerInterface::class)
        );
    }

    /**
     * @param list<string> $symbols
     * @return array<string, BistSymbol>
     */
    private function active(array $symbols): array
    {
        $map = [];
        foreach ($symbols as $symbol) {
            $map[$symbol] = new BistSymbol($symbol, $this->now);
        }

        return $map;
    }

    public function testFirstRunCreatesBaselineWithoutNewSymbols(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(3))->method('persist');
        $em->expects(self::once())->method('flush');

        $result = $this->service([], $em)->apply(['AKBNK', 'GARAN', 'THYAO'], $this->now);

        self::assertSame('baseline', $result['status']);
        self::assertSame(3, $result['baseline']);
        self::assertSame([], $result['new']);
    }

    public function testNewSymbolIsStoredAsDiscovered(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->with(self::callback(
            static fn ($entity): bool => $entity instanceof BistSymbol
                && $entity->getSymbol() === 'NEWCO'
                && $entity->getStatus() === BistSymbol::STATUS_DISCOVERED
        ));
        $em->expects(self::once())->method('flush');

        $existing = $this->active(['AKBNK', 'GARAN']);
        $result = $this->service($existing, $em)->apply(['AKBNK', 'GARAN', 'NEWCO'], $this->now);

        self::assertSame('applied', $result['status']);
        self::assertSame(['NEWCO'], $result['new']);
    }

    public function testSymbolBecomesInactiveAfterThreeMissesAndReactivatesWhenSeen(): void
    {
        $existing = $this->active(['AKBNK', 'GARAN', 'DEADCO']);
        $service = $this->service($existing);

        $first = $service->apply(['AKBNK', 'GARAN'], $this->now);
        self::assertSame(['DEADCO'], $first['missing']);
        self::assertSame(BistSymbol::STATUS_ACTIVE, $existing['DEADCO']->getStatus());

        $second = $service->apply(['AKBNK', 'GARAN'], $this->now);
        self::assertSame(['DEADCO'], $second['missing']);

        $third = $service->apply(['AKBNK', 'GARAN'], $this->now);
        self::assertSame(['DEADCO'], $third['inactive']);
        self::assertSame(BistSymbol::STATUS_INACTIVE, $existing['DEADCO']->getStatus());
        self::assertNotNull($existing['DEADCO']->getInactiveAt());

        $back = $service->apply(['AKBNK', 'GARAN', 'DEADCO'], $this->now);
        self::assertSame(['DEADCO'], $back['reactivated']);
        self::assertSame(BistSymbol::STATUS_ACTIVE, $existing['DEADCO']->getStatus());
        self::assertSame(0, $existing['DEADCO']->getMissCount());
    }

    public function testSeenSymbolResetsMissCount(): void
    {
        $existing = $this->active(['AKBNK', 'GARAN', 'THYAO']);
        $service = $this->service($existing);

        $service->apply(['AKBNK', 'GARAN'], $this->now);
        self::assertSame(1, $existing['THYAO']->getMissCount());

        $service->apply(['AKBNK', 'GARAN', 'THYAO'], $this->now);
        self::assertSame(0, $existing['THYAO']->getMissCount());
    }

    public function testTooSmallListIsNotApplied(): void
    {
        $symbols = ['A1', 'B1', 'C1', 'D1', 'E1', 'F1', 'G1', 'H1', 'I1', 'J1'];
        $existing = $this->active($symbols);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        $result = $this->service($existing, $em)->apply(['A1', 'B1', 'C1', 'D1', 'E1'], $this->now);

        self::assertSame('aborted', $result['status']);
        foreach ($existing as $row) {
            self::assertSame(0, $row->getMissCount());
            self::assertSame(BistSymbol::STATUS_ACTIVE, $row->getStatus());
        }
    }

    public function testDryRunDoesNotWrite(): void
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('persist');
        $em->expects(self::never())->method('flush');

        $existing = $this->active(['AKBNK', 'GARAN']);
        $result = $this->service($existing, $em)->apply(['AKBNK', 'GARAN', 'NEWCO'], $this->now, true);

        self::assertSame(['NEWCO'], $result['new']);
    }
}