<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Support;

use InvalidArgumentException;
use Usamamuneerchaudhary\Slipway\Model\Service;

/**
 * Known backing services. Credentials here are throwaway values for ephemeral CI
 * containers that are destroyed after each run; they protect nothing real.
 *
 * "{host}" in appEnv is replaced by each driver (127.0.0.1 or the service alias).
 */
final class ServiceCatalog
{
    /** @var array<string,Service>|null */
    private static ?array $services = null;

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::all());
    }

    public static function has(string $name): bool
    {
        return isset(self::all()[$name]);
    }

    public static function get(string $name): Service
    {
        return self::all()[$name] ?? throw new InvalidArgumentException("Unknown service [{$name}].");
    }

    /**
     * The catalog service with per-project options applied.
     *
     * @param array<string,mixed> $options Output of options(): version, image, tmpfs.
     */
    public static function configured(string $name, array $options): Service
    {
        $service = self::get($name);
        $changes = [];

        if (isset($options['image'])) {
            $changes['image'] = $options['image'];
        } elseif (isset($options['version'])) {
            $changes['image'] = self::repository($service->image) . ':' . $options['version'];
        }

        if (($options['tmpfs'] ?? false) === true) {
            $changes['tmpfs'] = true;
        }

        return $changes === [] ? $service : $service->with($changes);
    }

    /**
     * Parse a services setting: a list of aliases, or a map of alias => options, or a mix:
     * ['mysql', 'redis'] or ['mysql' => ['version' => '8.0', 'tmpfs' => true], 'redis'].
     *
     * @return array<string,array<string,mixed>> alias => validated options
     * @throws InvalidArgumentException With every problem, one per line.
     */
    public static function parse(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('must be a list of service names, or a map of name => options such as [\'mysql\' => [\'version\' => \'8.0\']]');
        }

        $out = [];
        $errors = [];
        foreach ($value as $key => $entry) {
            if (is_int($key) && is_string($entry)) {
                $name = $entry;
                $options = [];
            } elseif (is_string($key) && ($entry === true || $entry === [])) {
                $name = $key;
                $options = [];
            } elseif (is_string($key) && is_array($entry)) {
                $name = $key;
                $options = $entry;
            } else {
                $errors[] = 'entries must be a service name or name => [options]';
                continue;
            }

            if (! self::has($name)) {
                $errors[] = sprintf('unknown service [%s]; available: %s', $name, implode(', ', self::names()));
                continue;
            }

            try {
                $out[$name] = self::options($options, $name);
            } catch (InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }

        if ($errors !== []) {
            throw new InvalidArgumentException(implode("\n", array_values(array_unique($errors))));
        }

        return $out;
    }

    /**
     * Validate one service's options.
     *
     * @param array<mixed> $options
     * @return array{version?:string,image?:string,tmpfs?:bool}
     */
    public static function options(array $options, string $name): array
    {
        $out = [];
        foreach ($options as $key => $value) {
            switch ($key) {
                case 'version':
                    if (is_int($value) || is_float($value)) {
                        $value = (string) $value;
                    }
                    if (! is_string($value) || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $value) !== 1) {
                        throw new InvalidArgumentException("{$name}.version: must be an image tag such as \"8.0\"");
                    }
                    $out['version'] = $value;
                    break;

                case 'image':
                    if (! is_string($value) || preg_match('#^[A-Za-z0-9][A-Za-z0-9._/:@-]*$#D', $value) !== 1) {
                        throw new InvalidArgumentException("{$name}.image: must be an image reference such as \"mariadb:11\"");
                    }
                    $out['image'] = $value;
                    break;

                case 'tmpfs':
                    if (! is_bool($value)) {
                        throw new InvalidArgumentException("{$name}.tmpfs: must be true or false");
                    }
                    $out['tmpfs'] = $value;
                    break;

                default:
                    throw new InvalidArgumentException("{$name}: unknown option [{$key}]; allowed: version, image, tmpfs");
            }
        }

        if (isset($out['version'], $out['image'])) {
            throw new InvalidArgumentException("{$name}: set version or image, not both");
        }

        return $out;
    }

    /** "mysql:8.4" => "mysql", "registry:5000/db:1" => "registry:5000/db". */
    private static function repository(string $image): string
    {
        $slash = strrpos($image, '/');
        $colon = strrpos($image, ':');

        return $colon !== false && ($slash === false || $colon > $slash) ? substr($image, 0, $colon) : $image;
    }

    /** @return array<string,Service> */
    private static function all(): array
    {
        return self::$services ??= [
            'mysql' => new Service(
                name: 'mysql',
                image: 'mysql:8.4',
                env: ['MYSQL_ROOT_PASSWORD' => 'password', 'MYSQL_DATABASE' => 'testing'],
                ports: [3306],
                appEnv: [
                    'DB_CONNECTION' => 'mysql',
                    'DB_HOST' => '{host}',
                    'DB_PORT' => '3306',
                    'DB_DATABASE' => 'testing',
                    'DB_USERNAME' => 'root',
                    'DB_PASSWORD' => 'password',
                ],
                healthCmd: 'mysqladmin ping -h 127.0.0.1 -uroot -ppassword',
                dataDir: '/var/lib/mysql',
            ),
            'postgres' => new Service(
                name: 'postgres',
                image: 'postgres:17',
                env: ['POSTGRES_PASSWORD' => 'password', 'POSTGRES_DB' => 'testing'],
                ports: [5432],
                appEnv: [
                    'DB_CONNECTION' => 'pgsql',
                    'DB_HOST' => '{host}',
                    'DB_PORT' => '5432',
                    'DB_DATABASE' => 'testing',
                    'DB_USERNAME' => 'postgres',
                    'DB_PASSWORD' => 'password',
                ],
                healthCmd: 'pg_isready -U postgres',
                dataDir: '/var/lib/postgresql',
            ),
            'redis' => new Service(
                name: 'redis',
                image: 'redis:7',
                ports: [6379],
                appEnv: [
                    'REDIS_HOST' => '{host}',
                    'REDIS_PORT' => '6379',
                ],
                healthCmd: 'redis-cli ping',
                dataDir: '/data',
            ),
        ];
    }
}
