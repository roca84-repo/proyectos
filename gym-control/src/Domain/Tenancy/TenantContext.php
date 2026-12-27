<?php
declare(strict_types=1);

namespace App\Domain\Tenancy;

use App\Core\HttpException;

/**
 * Empresa activa de la petición. Se fija SOLO a partir del usuario autenticado
 * (middleware ResolveTenant); nunca desde datos enviados por el navegador.
 */
final class TenantContext
{
    private ?array $organization = null;
    private ?int $branchId = null;
    private array $branchIds = [];
    private bool $allBranches = false;

    public function set(array $organization, array $allowedBranchIds, bool $allBranches, ?int $branchId): void
    {
        $this->organization = $organization;
        $this->branchIds = array_map('intval', $allowedBranchIds);
        $this->allBranches = $allBranches;
        $this->branchId = $branchId;
    }

    /** Vuelve a leer la empresa (tras cambiar sus ajustes). */
    public function refreshOrganization(): void
    {
        if ($this->organization) {
            $this->organization = db()->one('SELECT * FROM organizations WHERE id = ?', [$this->organization['id']]) ?: $this->organization;
        }
    }

    public function clear(): void
    {
        $this->organization = null;
        $this->branchId = null;
        $this->branchIds = [];
        $this->allBranches = false;
    }

    public function has(): bool
    {
        return $this->organization !== null;
    }

    public function id(): int
    {
        if ($this->organization === null) {
            throw new \LogicException('Consulta de empresa sin contexto de empresa');
        }
        return (int) $this->organization['id'];
    }

    public function organization(): array
    {
        return $this->organization ?? throw new \LogicException('Sin contexto de empresa');
    }

    public function branchId(): ?int
    {
        return $this->branchId;
    }

    public function allowedBranchIds(): array
    {
        return $this->branchIds;
    }

    public function hasAllBranches(): bool
    {
        return $this->allBranches;
    }

    public function canUseBranch(int $branchId): bool
    {
        return in_array($branchId, $this->branchIds, true);
    }

    public function assertBranch(int $branchId): void
    {
        if (!$this->canUseBranch($branchId)) {
            throw new HttpException(403, 'No tienes acceso a esa sucursal.');
        }
    }
}
