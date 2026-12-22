<?php

declare(strict_types=1);

namespace Shaim\Comgate\WcCore;

/**
 * Thin wrapper over the WP options API with a fixed key prefix.
 *
 * Mirrors the role of PrestaShop's Configuration::get/updateValue, but every
 * key is namespaced (shaim_<key>) so suite options never collide with other
 * plugins.
 */
final class Config
{
    private string $prefix;

    public function __construct(string $prefix = 'shaim')
    {
        $this->prefix = rtrim($prefix, '_');
    }

    public function key(string $name): string
    {
        return $this->prefix . '_' . ltrim($name, '_');
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function get(string $name, $default = null)
    {
        return get_option($this->key($name), $default);
    }

    /**
     * @param mixed     $value
     * @param bool|null $autoload null = nechá rozhodnout WP (default); false u velkých
     *                            / admin-only hodnot, ať nezatěžují alloptions na frontendu.
     */
    public function set(string $name, $value, ?bool $autoload = null): bool
    {
        return update_option($this->key($name), $value, $autoload);
    }

    public function delete(string $name): bool
    {
        return delete_option($this->key($name));
    }

    public function getBool(string $name, bool $default = false): bool
    {
        $value = $this->get($name, $default ? 'yes' : 'no');

        return in_array($value, [true, 'yes', '1', 1], true);
    }
}
