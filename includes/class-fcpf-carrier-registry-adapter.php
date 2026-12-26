<?php
if (!defined('ABSPATH')) { exit; }
/**
 * Request-scoped compatibility adapter for FluentCart 2.3.3 CarrierManager.
 * No persistent data is modified. Not activated until the checkout bridge is ready.
 */
final class FCPF_Carrier_Registry_Adapter {
    private $manager;
    private array $original = [];
    private bool $active = false;

    public function __construct($manager) {
        if (!is_object($manager) || !method_exists($manager, 'all')) {
            throw new \InvalidArgumentException('FluentCart carrier manager required');
        }
        $this->manager = $manager;
    }

    /** Snapshot enabled/disabled providers without triggering any shipping quote. */
    public function snapshot(): array {
        return $this->manager->all();
    }

    /**
     * Replace the carrier registry only within this PHP request.
     * Caller must pass complete CarrierContract implementations and must restore
     * the original registry before handling non-checkout operations.
     */
    public function replace(array $carriers): bool {
        if ($this->active) return false;
        $contract = 'FluentCart\\App\\Modules\\Shipping\\Carriers\\Contracts\\CarrierContract';
        if (!interface_exists($contract) || !$carriers) return false;
        foreach ($carriers as $slug => $carrier) {
            if (!is_string($slug) || !preg_match('/^[a-z0-9_-]+$/', $slug) || !($carrier instanceof $contract)) return false;
        }
        $property = $this->registryProperty();
        if (!$property) return false;
        $this->original = $property->getValue($this->manager);
        if (!is_array($this->original)) { $this->original = []; return false; }
        try {
            $property->setValue($this->manager, $carriers);
            $this->active = true;
            return true;
        } catch (\Throwable $e) {
            try { $property->setValue($this->manager, $this->original); } catch (\Throwable $ignored) {}
            $this->original = [];
            return false;
        }
    }

    public function restore(): void {
        if (!$this->active) return;
        $property = $this->registryProperty();
        if ($property) $property->setValue($this->manager, $this->original);
        $this->original = [];
        $this->active = false;
    }

    /**
     * Run a single checkout operation against an isolated carrier view.
     * Always restore the original registry, including on exceptions.
     * Never use this to change carrier availability across asynchronous requests.
     *
     * @param array $carriers Complete carrier registry for the scoped operation.
     * @param callable $callback Checkout rate collection/validation callback.
     * @return mixed
     */
    public function withCarriers(array $carriers, callable $callback) {
        if (!$this->replace($carriers)) {
            throw new \RuntimeException('Unable to establish isolated carrier context');
        }
        try {
            return $callback();
        } finally {
            $this->restore();
        }
    }

    public function __destruct() { $this->restore(); }

    private function registryProperty(): ?\ReflectionProperty {
        try {
            $property = new \ReflectionProperty($this->manager, 'carriers');
            if (!$property->isProtected() || $property->isStatic()) return null;
            if ($property->getDeclaringClass()->getName() !== 'FluentCart\\App\\Modules\\Shipping\\Carriers\\Core\\CarrierManager') return null;
            $property->setAccessible(true);
            return $property;
        } catch (\ReflectionException $e) { return null; }
    }
}
