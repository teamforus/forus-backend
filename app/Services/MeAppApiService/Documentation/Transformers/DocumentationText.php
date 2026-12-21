<?php

namespace App\Services\MeAppApiService\Documentation\Transformers;

use App\Models\Permission;
use App\Services\MeAppApiService\Documentation\Catalogs\DescriptionCatalog;
use App\Services\MeAppApiService\Documentation\Schemas\DescribedSchema;
use Dedoc\Scramble\Contracts\DocumentTransformer;
use Dedoc\Scramble\Exceptions\OpenApiReferenceTargetNotFoundException;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\MediaType;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\RequestBodyObject;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Illuminate\Support\Facades\Config;

class DocumentationText implements DocumentTransformer
{
    private DescriptionCatalog $catalog;
    private array $components;
    private array $targets = [];

    /**
     * @param OpenApi $document
     * @param OpenApiContext $context
     * @return void
     */
    public function handle(OpenApi $document, OpenApiContext $context): void
    {
        $this->catalog = DescriptionCatalog::load($context->config->name);
        $this->targets = [];

        $values = [
            'scan_permission' => Permission::SCAN_VOUCHERS,
            'maximum_extra_cash' => number_format(Config::get('forus.transactions.max_amount_extra_cash'), 2, '.', ''),
        ];

        $info = $this->catalog->section('info');
        $this->catalog->checkKeys($info, ['title', 'description'], 'info');

        foreach ($info as $key => $text) {
            $document->info->{$key} = $this->catalog->render($text, $values, "info.$key");
        }

        $endpoints = $this->catalog->section('endpoints');
        $defaultParameters = $this->catalog->section('parameters');

        foreach ($endpoints as $name => $entry) {
            $this->catalog->checkKeys($entry, [
                'summary', 'description', 'parameters', 'request', 'responses',
            ], "endpoints.$name");
        }

        foreach ($document->paths as $path) {
            foreach ($path->operations as $operation) {
                $name = $operation->getAttribute('mobile_route_name');
                $operationValues = [...$values, ...$operation->getAttribute('documentation_values', [])];
                $this->applyParameters($operation, $defaultParameters, $operationValues, 'defaults.parameters', false);

                if (array_key_exists('parameters', $endpoints[$name] ?? [])) {
                    $parameterPath = "endpoints.$name.parameters";
                    $parameters = $this->catalog->map($endpoints[$name]['parameters'], $parameterPath);
                    $this->applyParameters($operation, $parameters, $operationValues, $parameterPath, true);
                }
            }
        }

        $schemas = [];
        $variants = [];

        foreach ($document->components->schemas as $class => $schema) {
            $name = $document->components->uniqueSchemaName($class);
            $schemas[$name] = $class;
            $variants[$name] = $schema->type->getAttribute('description_variants', []);
        }

        $this->components = $this->catalog->describeComponents(
            $document->components->serializeAs31()['schemas'] ?? [],
            $values,
            $variants,
        );

        foreach (array_keys($this->catalog->section('schemas')) as $name) {
            $class = $schemas[$name];
            $document->components->schemas[$class] = new DescribedSchema(
                $document->components->schemas[$class],
                $this->components[$name],
            );
        }

        $appliedEndpoints = [];

        foreach ($document->paths as $path) {
            foreach ($path->operations as $operation) {
                $name = $operation->getAttribute('mobile_route_name');
                $operationValues = [...$values, ...$operation->getAttribute('documentation_values', [])];
                $responses = $this->catalog->section('responses');

                if (!$operation->getAttribute('requires_session')) {
                    unset($responses[401]);
                }

                $this->applyOperation($operation, [
                    'responses' => $responses,
                    'response_headers' => $this->catalog->section('response_headers'),
                ], $operationValues, 'defaults', false);

                if (isset($endpoints[$name])) {
                    $this->applyOperation($operation, $endpoints[$name], $operationValues, "endpoints.$name", true);
                    $appliedEndpoints[$name] = true;
                }
            }
        }

        foreach (array_diff_key($endpoints, $appliedEndpoints) as $name => $entry) {
            $this->catalog->fail("endpoints.$name", 'Route is not present in this document. Validate a full export.');
        }

        foreach ($this->catalog->section('parameters') as $location => $parameters) {
            foreach ($parameters as $name => $text) {
                $this->requireDefaultTarget("parameters.$location.$name");
            }
        }

        foreach (['responses', 'response_headers'] as $section) {
            foreach ($this->catalog->section($section) as $name => $text) {
                $this->requireDefaultTarget("$section.$name");
            }
        }
    }

    /**
     * @param string $path
     * @return void
     */
    private function requireDefaultTarget(string $path): void
    {
        if (!isset($this->targets[$path])) {
            $this->catalog->fail($path, 'Default text matches no generated target. Validate a full export.');
        }
    }

    /**
     * @param Operation $operation
     * @param array $entry
     * @param array $values
     * @param string $path
     * @param bool $strict
     * @return void
     */
    private function applyOperation(Operation $operation, array $entry, array $values, string $path, bool $strict): void
    {
        foreach (['responses', 'response_headers', 'request'] as $key) {
            if (array_key_exists($key, $entry)) {
                $this->catalog->map($entry[$key], "$path.$key");
            }
        }

        foreach (['summary', 'description'] as $key) {
            if (array_key_exists($key, $entry)) {
                $operation->{$key} = $this->catalog->render($entry[$key], $values, "$path.$key");
            }
        }

        if (isset($entry['request'])) {
            if (!$operation->requestBodyObject) {
                $this->catalog->fail("$path.request", 'Operation has no request body.');
            }

            $body = $operation->requestBodyObject;
            $body = clone ($body instanceof Reference ? $body->resolve() : $body);
            $this->applyContent($body, $entry['request'], $values, "$path.request");
            $operation->requestBodyObject = $body;
        }

        $responses = [];

        foreach ($operation->responses as $index => $response) {
            try {
                $resolved = $response instanceof Reference ? $response->resolve() : $response;
            } catch (OpenApiReferenceTargetNotFoundException) {
                // Scramble also skips references removed by its response cleanup transformer.
                continue;
            }

            if (!$strict && $response instanceof Response && $response->code >= 400) {
                $this->describeErrorFields($response, $values);
            }

            $responses[(string) $resolved->code] = [$index, $resolved];
            $this->targets["responses.$resolved->code"] = true;

            foreach (array_keys($resolved->headers) as $name) {
                $this->targets["response_headers.$name"] = true;
            }
        }

        $headers = $this->catalog->map($entry['response_headers'] ?? [], "$path.response_headers");

        foreach ($responses as $code => [$index, $response]) {
            if (!array_intersect_key($response->headers, $headers)) {
                continue;
            }

            $response = clone $response;
            $this->applyHeaders($response, $headers, $values, "$path.responses.$code", false);
            $operation->responses[$index] = $response;
            $responses[$code] = [$index, $response];
        }

        foreach ($this->catalog->map($entry['responses'] ?? [], "$path.responses") as $code => $text) {
            if (!isset($responses[$code])) {
                if ($strict) {
                    $this->catalog->fail("$path.responses.$code", 'Response status does not exist.');
                }

                continue;
            }

            [$index, $response] = $responses[$code];
            $response = clone $response;
            $this->applyContent($response, $text, $values, "$path.responses.$code");
            $operation->responses[$index] = $response;
        }
    }

    /**
     * @param Response $response
     * @param array $values
     * @return void
     */
    private function describeErrorFields(Response $response, array $values): void
    {
        if (!isset($response->content['application/json'])) {
            return;
        }

        $schema = $response->getContent('application/json');

        if (!$schema instanceof Schema || !$schema->type instanceof ObjectType) {
            return;
        }

        foreach ($this->catalog->section('error_fields') as $name => $text) {
            $property = $schema->type->properties[$name] ?? null;

            if ($property && $property->description === '') {
                $property->setDescription($this->catalog->render($text, $values, "error_fields.$name"));
            }
        }
    }

    /**
     * @param Operation $operation
     * @param array $entries
     * @param array $values
     * @param string $path
     * @param bool $strict
     * @return void
     */
    private function applyParameters(
        Operation $operation,
        array $entries,
        array $values,
        string $path,
        bool $strict,
    ): void {
        $this->catalog->checkKeys($entries, ['query', 'header', 'path', 'cookie'], $path);

        foreach ($entries as $location => $parameters) {
            foreach ($this->catalog->map($parameters, "$path.$location") as $name => $text) {
                $found = false;

                foreach ($operation->parameters as $index => $parameter) {
                    $parameter = $parameter instanceof Reference ? $parameter->resolve() : $parameter;

                    if ($parameter->in !== $location || $parameter->name !== $name) {
                        continue;
                    }

                    $found = true;
                    $this->targets["parameters.$location.$name"] = true;
                    $parameter = clone $parameter;
                    $parameter->description = $this->catalog->render($text, $values, "$path.$location.$name");

                    if ($property = $parameter->getAttribute('query_request_property')) {
                        $property->description = $parameter->description;
                    }

                    $operation->parameters[$index] = $parameter;
                }

                if (!$found && $strict) {
                    $this->catalog->fail("$path.$location.$name", 'Parameter does not exist.');
                }
            }
        }
    }

    /**
     * @param Response|RequestBodyObject $target
     * @param mixed $entry
     * @param array $values
     * @param string $path
     * @return void
     */
    private function applyContent(Response|RequestBodyObject $target, mixed $entry, array $values, string $path): void
    {
        $this->catalog->checkKeys($entry, [
            'description', 'fields', ...($target instanceof Response ? ['headers'] : []),
        ], $path);

        if (array_key_exists('description', $entry)) {
            $target->description = $this->catalog->render($entry['description'], $values, "$path.description");
        }

        if (array_key_exists('fields', $entry)) {
            $this->applyBodyFields($target, $this->catalog->map($entry['fields'], "$path.fields"), $values, $path);
        }

        if ($target instanceof Response && array_key_exists('headers', $entry)) {
            $this->applyHeaders($target, $this->catalog->map($entry['headers'], "$path.headers"), $values, $path, true);
        }
    }

    /**
     * @param Response $response
     * @param array $entries
     * @param array $values
     * @param string $path
     * @param bool $strict
     * @return void
     */
    private function applyHeaders(Response $response, array $entries, array $values, string $path, bool $strict): void
    {
        foreach ($entries as $name => $text) {
            if (!isset($response->headers[$name])) {
                if ($strict) {
                    $this->catalog->fail("$path.headers.$name", 'Response header does not exist.');
                }

                continue;
            }

            $header = $response->headers[$name];
            $header = clone ($header instanceof Reference ? $header->resolve() : $header);
            $header->description = $this->catalog->render($text, $values, "$path.headers.$name");
            $response->headers[$name] = $header;
        }
    }

    /**
     * @param Response|RequestBodyObject $target
     * @param array $fields
     * @param array $values
     * @param string $path
     * @return void
     */
    private function applyBodyFields(Response|RequestBodyObject $target, array $fields, array $values, string $path): void
    {
        $missing = $fields;

        foreach ($target->content as $mediaType => $content) {
            if ($content instanceof Reference && $content->referenceType === 'mediaTypes') {
                $content = $content->resolve();
            }

            $content = $content instanceof MediaType ? clone $content : new MediaType(schema: $content);
            $source = $content->schema;

            if (!$source) {
                continue;
            }

            $source = $source instanceof Reference ? Schema::fromType($source) : $source;
            $schema = (array) $source->serializeAs31();
            $matched = false;

            foreach ($fields as $field => $text) {
                $fieldPath = "$path.fields.$field";

                if ($this->catalog->describeField($schema, $field, $text, $this->components, $values, $fieldPath)) {
                    unset($missing[$field]);
                    $matched = true;
                }
            }

            if ($matched) {
                $content->schema = new DescribedSchema($source, $schema);
                $target->addContent($mediaType, $content);
            }
        }

        foreach (array_keys($missing) as $field) {
            $this->catalog->fail("$path.fields.$field", 'Field does not exist in any body content schema.');
        }
    }
}
