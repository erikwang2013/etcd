<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 *
 * This file is part of erikwang2013/etcd.
 *
 * SPDX-License-Identifier: MIT
 */

namespace Erikwang2013\Etcd\Auth;

use Erikwang2013\Etcd\Transport\TransportInterface;

class RoleClient
{
    private TransportInterface $transport;

    public function __construct(TransportInterface $transport)
    {
        $this->transport = $transport;
    }

    public function add(string $name): array
    {
        $response = $this->transport->send('/v3/auth/role/add', ['name' => $name]);
        return ['header' => $response['header'] ?? []];
    }

    public function get(string $role): array
    {
        $response = $this->transport->send('/v3/auth/role/get', ['role' => $role]);
        $perms = [];
        foreach ($response['perm'] ?? [] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $key = $p['key'] ?? '';
            $rangeEnd = $p['range_end'] ?? '';
            $perms[] = [
                'permType'  => self::parsePermType($p['permType'] ?? 0),
                'key'       => is_string($key) ? self::decodeB64($key) : '',
                'range_end' => is_string($rangeEnd) ? self::decodeB64($rangeEnd) : '',
            ];
        }
        return [
            'header' => $response['header'] ?? [],
            'perm'   => $perms,
        ];
    }

    public function list(): array
    {
        $response = $this->transport->send('/v3/auth/role/list', []);
        return [
            'header' => $response['header'] ?? [],
            'roles'  => $response['roles'] ?? [],
        ];
    }

    /**
     * etcd gateway serializes the PermType enum as names ("READ"/"WRITE"/"READWRITE"); legacy ints still accepted.
     */
    private static function parsePermType(mixed $permType): int
    {
        if (is_numeric($permType)) {
            return (int) $permType;
        }
        if (is_string($permType)) {
            return ['READ' => 0, 'WRITE' => 1, 'READWRITE' => 2][strtoupper($permType)] ?? 0;
        }
        return 0;
    }

    private static function decodeB64(string $raw): string
    {
        $decoded = base64_decode($raw, true);
        return $decoded !== false ? $decoded : $raw;
    }

    public function delete(string $role): array
    {
        $response = $this->transport->send('/v3/auth/role/delete', ['role' => $role]);
        return ['header' => $response['header'] ?? []];
    }

    /**
     * Grant a permission to a role.
     *
     * @param int $permType 0=READ, 1=WRITE, 2=READWRITE
     */
    public function grantPermission(string $role, int $permType, string $key, string $rangeEnd = ''): array
    {
        $perm = [
            'permType' => $permType,
            'key'      => base64_encode($key),
        ];
        if ($rangeEnd !== '') {
            $perm['range_end'] = base64_encode($rangeEnd);
        }
        $response = $this->transport->send('/v3/auth/role/grant', [
            'name' => $role,
            'perm' => $perm,
        ]);
        return ['header' => $response['header'] ?? []];
    }

    public function revokePermission(string $role, string $key, string $rangeEnd = ''): array
    {
        $body = [
            'role' => $role,
            'key'  => base64_encode($key),
        ];
        if ($rangeEnd !== '') {
            $body['range_end'] = base64_encode($rangeEnd);
        }
        $response = $this->transport->send('/v3/auth/role/revoke', $body);
        return ['header' => $response['header'] ?? []];
    }
}
