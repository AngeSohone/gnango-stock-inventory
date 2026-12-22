<?php

declare(strict_types=1);

namespace Gnango\Catalog\Interfaces\Api;

use Gnango\Catalog\Application\Import\CatalogImport;
use Gnango\Catalog\Application\Import\Fields;
use Gnango\Catalog\Application\Import\FileReader;
use Gnango\Catalog\Domain\CatalogError;
use Gnango\Kernel\Http\Conditional;
use Gnango\Kernel\Http\GatewayActorResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `POST /api/v1/imports?filename=&kind=&apply=&mapping=` with the file as the raw body. Without `apply` nothing is written: the
 * answer is the plan, one row per line (create / update / skip / error). With `apply=true` the file is imported in one
 * transaction, and only when it has no error.
 */
#[AsController]
final readonly class ImportController
{
    public function __construct(private GatewayActorResolver $actors, private FileReader $files, private CatalogImport $import)
    {
    }

    #[Route('/api/v1/imports', methods: ['POST'])]
    public function import(Request $request): JsonResponse
    {
        $actor = $this->actors->resolve($request);
        $filename = trim((string) $request->query->get('filename', ''));
        if ($filename === '' || mb_strlen($filename) > 200) {
            throw new CatalogError('filename is required (1 to 200 characters)', 'INVALID_VALUE', 'filename');
        }
        $kind = $request->query->get('kind');
        if ($kind !== null && !in_array($kind, Fields::KINDS, true)) {
            throw new CatalogError('kind is categories, providers or products', 'INVALID_VALUE', 'kind');
        }
        if ((int) $request->headers->get('Content-Length', '0') > FileReader::MAX_FILE_BYTES) {
            throw new CatalogError('the file is larger than 10 MB', 'INVALID_IMPORT_FILE');
        }
        $tables = $this->files->read($filename, $request->getContent(), is_string($kind) ? $kind : null);
        [$plan, $applied] = ($this->import)($actor, $tables, $this->mappings($request), $request->query->getBoolean('apply'));

        return new JsonResponse([
            'applied' => $applied,
            'ok' => $plan->ok(),
            'errors' => $plan->errors(),
            'counts' => $this->object(array_map($this->object(...), $plan->counts())),
            'rows' => $plan->results,
            'mappings' => $this->object(array_map($this->object(...), $plan->mappings)),
            'unmapped' => $this->object($plan->unmapped),
            'opening_stock' => $plan->openingStock,
            'fields' => Fields::all(),
        ], 200, ['Cache-Control' => Conditional::NO_STORE]);
    }

    /** @return ?array<string, array<string, string>> */
    private function mappings(Request $request): ?array
    {
        $raw = $request->query->get('mapping');
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $message = 'mapping must be a JSON object {kind: {header: field}}';
        try {
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new CatalogError($message, 'INVALID_IMPORT_FILE');
        }
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new CatalogError($message, 'INVALID_IMPORT_FILE');
        }
        $out = [];
        foreach ($decoded as $kind => $headers) {
            if (!is_array($headers) || ($headers !== [] && array_is_list($headers))) {
                throw new CatalogError($message, 'INVALID_IMPORT_FILE');
            }
            foreach ($headers as $header => $field) {
                if (!is_string($field)) {
                    throw new CatalogError($message, 'INVALID_IMPORT_FILE');
                }
                $out[(string) $kind][(string) $header] = $field;
            }
            $out[(string) $kind] ??= [];
        }

        return $out;
    }

    /**
     * @param array<mixed> $values an empty map must be `{}` in JSON, not `[]`
     *
     * @return array<mixed>|\stdClass
     */
    private function object(array $values): array|\stdClass
    {
        return $values === [] ? new \stdClass() : $values;
    }
}
