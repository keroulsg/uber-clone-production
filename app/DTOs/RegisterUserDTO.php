<?php

namespace App\DTOs;

class RegisterUserDTO
{
    public function __construct(
        public readonly string $name,
        public readonly string $email,
        public readonly string $phone,
        public readonly string $password,
        public readonly string $role,
        public readonly ?string $gender = null,
        public readonly ?string $nationalId = null,
        public readonly ?array $nameParts = null,
    ) {}

    public static function fromRequest(array $data): self
    {
        $parts = isset($data['name_parts']) && is_array($data['name_parts'])
            ? array_values(array_map(fn ($p) => trim((string) $p), $data['name_parts']))
            : null;

        // The full name is the four parts joined; a client that still sends a
        // single name keeps it when there are no parts.
        $name = $parts ? implode(' ', $parts) : (string) ($data['name'] ?? '');

        return new self(
            name: $name,
            email: $data['email'],
            phone: $data['phone'],
            password: $data['password'],
            role: $data['role'],
            gender: $data['gender'] ?? null,
            nationalId: $data['national_id'] ?? null,
            nameParts: $parts,
        );
    }
}
