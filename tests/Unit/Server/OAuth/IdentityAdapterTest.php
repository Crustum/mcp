<?php
declare(strict_types=1);

use Crustum\Mcp\Server\OAuth\IdentityAdapter;

it('returns identifier from getIdentifier', function (): void {
    $identity = new class {
        public function getIdentifier(): string
        {
            return 'user-1';
        }
    };

    expect(IdentityAdapter::identifier($identity))->toBe('user-1');
});

it('prefers hasScope over can', function (): void {
    $identity = new class {
        public function hasScope(string $scope): bool
        {
            return $scope === 'content:read';
        }

        public function can(string $scope): bool
        {
            return false;
        }
    };

    expect(IdentityAdapter::hasScope($identity, 'content:read'))->toBeTrue()
        ->and(IdentityAdapter::hasScope($identity, 'content:write'))->toBeFalse();
});

it('falls back to can when hasScope is missing', function (): void {
    $identity = new class {
        public function can(string $scope): bool
        {
            return $scope === 'read-weather';
        }
    };

    expect(IdentityAdapter::hasScope($identity, 'read-weather'))->toBeTrue()
        ->and(IdentityAdapter::hasScope($identity, 'other'))->toBeFalse();
});

it('returns false for null identity', function (): void {
    expect(IdentityAdapter::hasScope(null, 'content:read'))->toBeFalse()
        ->and(IdentityAdapter::identifier(null))->toBeNull()
        ->and(IdentityAdapter::displayName(null))->toBeNull();
});
