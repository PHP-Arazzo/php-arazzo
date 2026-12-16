<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Discovery;

/**
 * Extracts concrete class FQCNs decorated with `#[As*]` plugin attributes from
 * PHP source files using PHP's native tokenizer (`token_get_all()`).
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class PluginFileTokenizer
{
    private int $nsDepth = 0;

    private int $braceDepth = 0;

    private int $prevId = 0;

    private bool $hasAttr = false;

    private bool $isAbstract = false;

    private PluginImportMap $imports;

    /** @var list<class-string> */
    private array $classes = [];

    private function __construct(private readonly PluginTokenCursor $cursor)
    {
        $this->imports = new PluginImportMap();
    }

    /**
     * @return list<class-string>
     */
    public static function extractFromFile(string $filePath): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return [];
        }

        $code = @file_get_contents($filePath);
        if (!is_string($code) || $code === '' || !str_contains($code, '#[')) {
            return [];
        }

        return self::extractFromCode($code);
    }

    /**
     * @return list<class-string>
     */
    public static function extractFromCode(string $code): array
    {
        $tokenizer = new self(new PluginTokenCursor(@token_get_all($code)));

        return $tokenizer->run();
    }

    /**
     * @return list<class-string>
     */
    private function run(): array
    {
        while (!$this->cursor->isAtEnd()) {
            $this->step();
        }

        return $this->classes;
    }

    private function step(): void
    {
        $token = $this->cursor->current();

        if (self::isOpenBrace($token)) {
            $this->braceDepth++;
            $this->resetModifiers();
            $this->cursor->advance();

            return;
        }

        if ($token === '}') {
            $this->closeBrace();
            $this->cursor->advance();

            return;
        }

        if ($this->braceDepth !== $this->nsDepth) {
            $this->cursor->advance();

            return;
        }

        $this->handleTopLevel($token);
    }

    /**
     * @param  array{int, string, int}|string  $token
     */
    private function handleTopLevel(array|string $token): void
    {
        if (!is_array($token)) {
            $this->resetModifiers();
            $this->prevId = 0;
            $this->cursor->advance();

            return;
        }

        $id = $token[0];
        if (PluginTokenCursor::isTrivia($id)) {
            $this->cursor->advance();

            return;
        }

        if ($this->dispatchKeyword($id)) {
            return;
        }

        $this->handleModifier($id);
        $this->prevId = $id;
        $this->cursor->advance();
    }

    private function dispatchKeyword(int $id): bool
    {
        if ($id === T_NAMESPACE) {
            $this->readNamespace();

            return true;
        }

        if ($id === T_USE) {
            $this->resetModifiers();
            PluginUseParser::parse($this->cursor, $this->imports);

            return true;
        }

        if ($id === T_ATTRIBUTE) {
            $this->hasAttr = PluginAttributeParser::hasPluginAttribute($this->cursor, $this->imports) || $this->hasAttr;

            return true;
        }

        if ($id === T_CLASS) {
            $this->readClass();

            return true;
        }

        return false;
    }

    private function handleModifier(int $id): void
    {
        if ($id === T_ABSTRACT) {
            $this->isAbstract = true;

            return;
        }

        if ($id === T_FINAL || $id === T_READONLY) {
            return;
        }

        $this->resetModifiers();
    }

    private function readNamespace(): void
    {
        $this->resetModifiers();
        $this->cursor->advance();
        $this->cursor->skipTrivia();

        if ($this->cursor->isAtEnd() || $this->cursor->isTokenId(T_NS_SEPARATOR)) {
            return;
        }

        $name = $this->cursor->consumeName() ?? '';
        $this->imports->reset($name);
        $this->cursor->skipTrivia();

        if ($this->cursor->isAtEnd()) {
            return;
        }

        if ($this->cursor->current() === '{') {
            $this->braceDepth++;
            $this->nsDepth = $this->braceDepth;
            $this->cursor->advance();

            return;
        }

        if ($this->cursor->current() === ';') {
            $this->cursor->advance();
        }
    }

    private function readClass(): void
    {
        $wasDoubleColon = $this->prevId === T_DOUBLE_COLON;
        $this->prevId = T_CLASS;
        $this->cursor->advance();

        if ($wasDoubleColon) {
            $this->resetModifiers();

            return;
        }

        $this->cursor->skipTrivia();
        if ($this->cursor->isTokenId(T_STRING)) {
            /** @var array{int, string, int} $nameToken */
            $nameToken = $this->cursor->next();
            if ($this->hasAttr && !$this->isAbstract) {
                $this->classes[] = $this->imports->qualifyClass($nameToken[1]);
            }
        }

        $this->resetModifiers();
    }

    private function closeBrace(): void
    {
        $this->braceDepth = max(0, $this->braceDepth - 1);
        if ($this->braceDepth < $this->nsDepth) {
            $this->nsDepth = 0;
            $this->imports->reset('');
        }
        $this->resetModifiers();
    }

    private function resetModifiers(): void
    {
        $this->hasAttr = false;
        $this->isAbstract = false;
    }

    /**
     * @param  array{int, string, int}|string  $token
     */
    private static function isOpenBrace(array|string $token): bool
    {
        if ($token === '{') {
            return true;
        }

        return is_array($token) && ($token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES);
    }
}
