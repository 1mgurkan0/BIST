<?php

namespace App\Entity;

use App\Repository\BistSymbolRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: BistSymbolRepository::class)]
#[ORM\Table(name: 'bist_symbol')]
#[ORM\UniqueConstraint(name: 'UNIQ_BIST_SYMBOL_SYMBOL', columns: ['symbol'])]
#[ORM\Index(name: 'IDX_BIST_SYMBOL_STATUS', columns: ['status'])]
class BistSymbol
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_DISCOVERED = 'discovered';
    public const STATUS_INACTIVE = 'inactive';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    private string $symbol;

    #[ORM\Column(length: 20)]
    private string $status;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $missCount = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $firstSeenAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $lastSeenAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $inactiveAt = null;

    public function __construct(string $symbol, \DateTimeImmutable $now, string $status = self::STATUS_ACTIVE)
    {
        $this->symbol = strtoupper(trim($symbol));
        $this->status = in_array($status, [self::STATUS_ACTIVE, self::STATUS_DISCOVERED, self::STATUS_INACTIVE], true)
            ? $status
            : self::STATUS_ACTIVE;
        $this->firstSeenAt = $now;
        $this->lastSeenAt = $now;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSymbol(): string
    {
        return $this->symbol;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getMissCount(): int
    {
        return $this->missCount;
    }

    public function getFirstSeenAt(): \DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    public function getLastSeenAt(): \DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function getInactiveAt(): ?\DateTimeImmutable
    {
        return $this->inactiveAt;
    }

    /** Listede gorundu. Inactive iken tekrar gorulduyse true doner (yeniden aktif oldu). */
    public function seen(\DateTimeImmutable $now): bool
    {
        $wasInactive = $this->status === self::STATUS_INACTIVE;
        $this->lastSeenAt = $now;
        $this->missCount = 0;

        if ($wasInactive) {
            $this->status = self::STATUS_ACTIVE;
            $this->inactiveAt = null;
        }

        return $wasInactive;
    }

    /** Listede yoktu. Limite ulasip inactive olduysa true doner. */
    public function missed(\DateTimeImmutable $now, int $limit): bool
    {
        if ($this->status === self::STATUS_INACTIVE) {
            return false;
        }

        $this->missCount++;
        if ($this->missCount >= $limit) {
            $this->status = self::STATUS_INACTIVE;
            $this->inactiveAt = $now;

            return true;
        }

        return false;
    }
}