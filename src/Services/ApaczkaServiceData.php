<?php

declare(strict_types=1);

namespace Core45\Apaczka\Services;

use Core45\Apaczka\Models\ApaczkaService;

/**
 * Readonly snapshot of one apaczka_services row. Plain scalars only, so it caches safely.
 */
final readonly class ApaczkaServiceData
{
    public function __construct(
        public string $serviceId,
        public string $name,
        public string $supplier,
        public bool $domestic,
        public bool $pickupCourier,
        public bool $doorToDoor,
        public bool $doorToPoint,
        public bool $pointToPoint,
        public bool $pointToDoor,
        public bool $codCapable,
        public ?string $pointsType,
    ) {}

    public static function fromModel(ApaczkaService $service): self
    {
        return new self(
            serviceId: $service->service_id,
            name: $service->name,
            supplier: $service->supplier,
            domestic: $service->domestic,
            pickupCourier: $service->pickup_courier,
            doorToDoor: $service->door_to_door,
            doorToPoint: $service->door_to_point,
            pointToPoint: $service->point_to_point,
            pointToDoor: $service->point_to_door,
            codCapable: $service->cod_capable,
            pointsType: $service->points_type,
        );
    }

    /**
     * @param  array<string, mixed>  $data  the shape toArray() returns
     */
    public static function fromArray(array $data): self
    {
        return new self(
            serviceId: (string) $data['service_id'],
            name: (string) $data['name'],
            supplier: (string) $data['supplier'],
            domestic: (bool) $data['domestic'],
            pickupCourier: (bool) $data['pickup_courier'],
            doorToDoor: (bool) $data['door_to_door'],
            doorToPoint: (bool) $data['door_to_point'],
            pointToPoint: (bool) $data['point_to_point'],
            pointToDoor: (bool) $data['point_to_door'],
            codCapable: (bool) $data['cod_capable'],
            pointsType: isset($data['points_type']) ? (string) $data['points_type'] : null,
        );
    }

    /**
     * @return array{service_id: string, name: string, supplier: string, domestic: bool, pickup_courier: bool, door_to_door: bool, door_to_point: bool, point_to_point: bool, point_to_door: bool, cod_capable: bool, points_type: string|null}
     */
    public function toArray(): array
    {
        return [
            'service_id' => $this->serviceId,
            'name' => $this->name,
            'supplier' => $this->supplier,
            'domestic' => $this->domestic,
            'pickup_courier' => $this->pickupCourier,
            'door_to_door' => $this->doorToDoor,
            'door_to_point' => $this->doorToPoint,
            'point_to_point' => $this->pointToPoint,
            'point_to_door' => $this->pointToDoor,
            'cod_capable' => $this->codCapable,
            'points_type' => $this->pointsType,
        ];
    }
}
