<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Framework\Laravel;

/**
 * One thing a service provider hands the framework: a migration directory, a config file merged
 * under a key, a view directory under a namespace, a route file, or a middleware alias.
 *
 * A registration whose path or name is computed is kept rather than dropped, with `$target`
 * null and `$reason` saying why, so an answer that depends on it can say what it did not read.
 */
final readonly class ProviderRegistration
{
    /**
     * @param  string  $provider  the provider's fully-qualified name
     * @param  string  $path  display path of the provider's file
     * @param  ?string  $target  absolute path of the directory or file registered, or the
     *                           middleware class an alias names; null when not followed
     * @param  ?string  $key  the config key, view namespace or middleware alias, when there is one
     */
    public function __construct(
        public string $kind,
        public string $provider,
        public string $path,
        public int $line,
        public ?string $target,
        public ?string $key = null,
        public ?string $reason = null,
    ) {}

    public function followed(): bool
    {
        return $this->target !== null;
    }

    /**
     * The call that makes a registration of this kind, to name it in a note.
     */
    public function method(): string
    {
        return match ($this->kind) {
            ServiceProviders::MIGRATIONS => 'loadMigrationsFrom() call',
            ServiceProviders::CONFIG => 'mergeConfigFrom() call',
            ServiceProviders::VIEWS => 'loadViewsFrom() call',
            ServiceProviders::ROUTES => 'loadRoutesFrom() call',
            default => 'aliasMiddleware() call',
        };
    }

    public function site(): string
    {
        return $this->path.':'.$this->line;
    }
}
