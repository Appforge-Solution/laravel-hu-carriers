<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Packeta;

use AppForge\HuCarriers\Exceptions\CarrierException;
use AppForge\HuCarriers\Exceptions\ParcelNotFoundException;
use AppForge\HuCarriers\Http\Transport;
use AppForge\HuCarriers\Support\GuardsSecrets;
use AppForge\HuCarriers\Support\SecretVault;
use DOMDocument;
use DOMElement;
use JsonSerializable;
use SensitiveParameter;

/**
 * Low-level gateway to the Packeta XML API (`https://www.zasilkovna.cz/api/rest`).
 * Writes are never repeated after a connection failure.
 */
final class PacketaClient implements JsonSerializable
{
    use GuardsSecrets;

    public const ENDPOINT = 'https://www.zasilkovna.cz/api/rest';

    private const MAX_RESPONSE_BYTES = 12_000_000;

    public function __construct(
        private readonly Transport $transport,
        #[SensitiveParameter]
        string $apiPassword,
        private readonly string $endpoint = self::ENDPOINT,
    ) {
        SecretVault::put($this, ['apiPassword' => $apiPassword]);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['apiPassword' => '[redacted]', 'endpoint' => $this->endpoint];
    }

    /**
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /**
     * Calls an API method and returns its `<result>` element.
     *
     * @param  array<string, string|array<string, string>>  $arguments
     */
    public function call(string $method, array $arguments, bool $readOnly = false): DOMElement
    {
        $response = $this->transport->send('POST', $this->endpoint, [
            'body' => $this->requestXml($method, $arguments),
            'headers' => ['Content-Type' => 'application/xml', 'Accept' => 'application/xml'],
            'allow_redirects' => false,
        ], $readOnly);

        if (! $response->successful()) {
            throw CarrierException::http('packeta', $method, $response->status, $response->body);
        }

        $root = $this->parse($response->body, $method);
        $status = self::text($root, 'status');

        if ($status === 'fault') {
            $fault = self::text($root, 'fault');
            $code = preg_match('/^[A-Za-z]{1,70}Fault$/D', $fault) === 1 ? $fault : 'carrier_fault';
            $detail = trim(self::text($root, 'string'));
            $message = sprintf('%s refused the request: %s%s', $method, $code, $detail === '' ? '' : ' ('.mb_substr($detail, 0, 300).')');

            if ($code === 'PacketIdFault' || $code === 'PacketIdsFault') {
                throw ParcelNotFoundException::withCode('packeta', $code, $message);
            }

            throw CarrierException::withCode('packeta', $code, $message);
        }

        if ($status !== 'ok') {
            throw CarrierException::invalidResponse('packeta', $method);
        }

        return self::child($root, 'result') ?? $root->ownerDocument?->createElement('result') ?? throw CarrierException::invalidResponse('packeta', $method);
    }

    /**
     * @param  array<string, string|array<string, string>>  $arguments
     */
    public function requestXml(string $method, array $arguments): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $root = $document->createElement($method);
        $document->appendChild($root);
        $this->append($document, $root, 'apiPassword', SecretVault::string($this, 'apiPassword'));

        foreach ($arguments as $name => $value) {
            if (is_array($value)) {
                $container = $document->createElement($name);
                $root->appendChild($container);

                foreach ($value as $key => $text) {
                    $this->append($document, $container, $key, $text);
                }
            } else {
                $this->append($document, $root, $name, $value);
            }
        }

        return (string) $document->saveXML();
    }

    public static function child(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === $name) {
                return $child;
            }
        }

        return null;
    }

    public static function text(DOMElement $parent, string $name): string
    {
        $child = self::child($parent, $name);

        return $child === null ? '' : trim($child->textContent);
    }

    private function parse(string $xml, string $method): DOMElement
    {
        if (strlen($xml) > self::MAX_RESPONSE_BYTES || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw CarrierException::invalidResponse('packeta', $method);
        }

        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $valid = $document->loadXML($xml, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $root = $document->documentElement;

        if (! $valid || ! $root instanceof DOMElement || $root->tagName !== 'response') {
            throw CarrierException::invalidResponse('packeta', $method);
        }

        return $root;
    }

    private function append(DOMDocument $document, DOMElement $parent, string $name, string $value): void
    {
        $element = $document->createElement($name);
        $element->appendChild($document->createTextNode($value));
        $parent->appendChild($element);
    }
}
