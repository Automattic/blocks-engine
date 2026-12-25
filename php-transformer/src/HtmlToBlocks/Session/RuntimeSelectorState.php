<?php
declare(strict_types=1);

namespace Automattic\BlocksEngine\PhpTransformer\HtmlToBlocks\Session;

/** Per-transform declared and superseded runtime selectors. */
final class RuntimeSelectorState
{
    /** @var array<string, true> */
    private array $superseded = array();

    /**
     * @param array<string, bool> $dom
     * @param array<string, bool> $behavioral
     * @param array<string, bool> $canvas
     * @param list<string>|null $motionNames Names with a motion word the page's scripts spell out; null when unknown.
     */
    public function __construct(
        private readonly array $dom,
        private readonly array $behavioral,
        private readonly array $canvas,
        private readonly ?array $motionNames = null
    ) {
    }

    /** @return array<string, bool> */
    public function domSelectors(): array
    {
        return $this->dom;
    }

    /** @return array<string, bool> */
    public function behavioralSelectors(): array
    {
        return $this->behavioral;
    }

    /** @return array<string, bool> */
    public function canvasSelectors(): array
    {
        return $this->canvas;
    }

    public function hasDom(string $selector): bool
    {
        return isset($this->dom[$selector]);
    }

    public function hasBehavioral(string $selector): bool
    {
        return isset($this->behavioral[$selector]);
    }

    public function hasCanvas(string $selector): bool
    {
        return isset($this->canvas[$selector]);
    }

    /**
     * Whether a script may address one of the names. True when what the
     * scripts name is unknown.
     *
     * @param list<string> $names
     */
    public function mayNameMotion(array $names): bool
    {
        return null === $this->motionNames || array() !== array_intersect($names, $this->motionNames);
    }

    public function hasRuntimeTargets(): bool
    {
        return array() !== $this->dom || array() !== $this->canvas;
    }

    public function supersede(string $selector): void
    {
        $this->superseded[$selector] = true;
    }

    /** @return array<int, string> */
    public function supersededSelectors(): array
    {
        return array_keys($this->superseded);
    }
}
