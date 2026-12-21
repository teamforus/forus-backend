<?php

namespace App\Services\MeAppApiService;

use App\Models\Identity;
use App\Services\MeAppApiService\Documentation\Extractors\DeleteBodyParametersExtractor;
use App\Services\MeAppApiService\Documentation\Extractors\MobileFormRequestExtractor;
use App\Services\MeAppApiService\Documentation\Inference\ArraySpreadInference;
use App\Services\MeAppApiService\Documentation\Inference\BaseJsonResourceInference;
use App\Services\MeAppApiService\Documentation\Inference\BooleanExpressionInference;
use App\Services\MeAppApiService\Documentation\Inference\ContainerResolveInference;
use App\Services\MeAppApiService\Documentation\Inference\EmptyObjectCastInference;
use App\Services\MeAppApiService\Documentation\Inference\ModelScalarListInference;
use App\Services\MeAppApiService\Documentation\Inference\ResourcePropertyInference;
use App\Services\MeAppApiService\Documentation\Inference\TranslatedAttributeInference;
use App\Services\MeAppApiService\Documentation\Inference\TranslatedColumnsInference;
use App\Services\MeAppApiService\Documentation\Responses\NoContentResponseExtension;
use App\Services\MeAppApiService\Documentation\Responses\ViewResponse;
use App\Services\MeAppApiService\Documentation\Transformers\DecimalRuleTransformer;
use App\Services\MeAppApiService\Documentation\Transformers\DocumentationExamples;
use App\Services\MeAppApiService\Documentation\Transformers\DocumentationText;
use App\Services\MeAppApiService\Documentation\Transformers\EmptyValidationErrorResponsesExtension;
use App\Services\MeAppApiService\Documentation\Transformers\MobileOperationTransformer;
use App\Services\MeAppApiService\Documentation\Transformers\MobileRequestBodyExtension;
use App\Services\MeAppApiService\Documentation\Transformers\SchemaGroups;
use Dedoc\Scramble\Configuration\OperationTransformers;
use Dedoc\Scramble\Configuration\ParametersExtractors;
use Dedoc\Scramble\OpenApiVersion;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Dedoc\Scramble\Support\OperationExtensions\ErrorResponsesExtension;
use Dedoc\Scramble\Support\OperationExtensions\ParameterExtractor\FormRequestParametersExtractor;
use Dedoc\Scramble\Support\OperationExtensions\RequestBodyExtension;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class ScrambleServiceProvider extends ServiceProvider
{
    /**
     * @return void
     */
    public function boot(): void
    {
        if (!class_exists(Scramble::class)) {
            return;
        }

        $docsEnabled = !$this->app->isProduction() && Config::get('me-app-api.docs_enabled');

        Scramble::configure()->expose(false);

        if (!$docsEnabled) {
            Config::set('scramble.dev_tools.enabled', false);
        }

        Gate::define('viewApiDocs', static fn (?Identity $identity = null): bool => $docsEnabled);

        Scramble::registerExtension(ArraySpreadInference::class);
        Scramble::registerExtension(BaseJsonResourceInference::class);
        Scramble::registerExtension(BooleanExpressionInference::class);
        Scramble::registerExtension(ContainerResolveInference::class);
        Scramble::registerExtension(EmptyObjectCastInference::class);
        Scramble::registerExtension(ModelScalarListInference::class);
        Scramble::registerExtension(ResourcePropertyInference::class);
        Scramble::registerExtension(TranslatedAttributeInference::class);
        Scramble::registerExtension(TranslatedColumnsInference::class);
        Scramble::registerExtension(NoContentResponseExtension::class);
        Scramble::registerExtension(ViewResponse::class);

        $descriptions = require __DIR__ . '/Documentation/descriptions.php';

        foreach (['requester', 'provider'] as $appKey) {
            $namespace = Config::get("me-app-api.$appKey.namespace");

            Scramble::registerApi($appKey, [
                'openapi_version' => OpenApiVersion::V3_1,
                'api_path' => trim($namespace, '/') . '/v1',
                'export_path' => storage_path("app/openapi-$appKey.json"),
                'ui' => ['title' => data_get(
                    $descriptions,
                    "$appKey.info.title",
                    data_get($descriptions, 'shared.info.title'),
                )],
                'security_strategy' => [MiddlewareAuthSecurityStrategy::class, ['middleware' => ['api.auth']]],
                'info' => [
                    'version' => '1.0.0',
                ],
            ])->routes(static fn (Route $route): bool => $route->named("mobile.$appKey.v1.*"))
                ->withRuleTransformers(DecimalRuleTransformer::class)
                ->withParametersExtractors(static function (ParametersExtractors $extractors): void {
                    $extractors->use(array_map(
                        static fn (string $extractor): string => $extractor === FormRequestParametersExtractor::class
                            ? MobileFormRequestExtractor::class
                            : $extractor,
                        [...$extractors->all(), DeleteBodyParametersExtractor::class],
                    ));
                })->withOperationTransformers(static function (OperationTransformers $transformers): void {
                    $transformers->use(array_map(
                        static fn (string $transformer): string => match ($transformer) {
                            RequestBodyExtension::class => MobileRequestBodyExtension::class,
                            ErrorResponsesExtension::class => EmptyValidationErrorResponsesExtension::class,
                            default => $transformer,
                        },
                        $transformers->all(),
                    ));

                    $transformers->append(MobileOperationTransformer::class);
                })
                ->withDocumentTransformers([
                    SchemaGroups::class,
                    DocumentationText::class,
                    DocumentationExamples::class,
                ]);

            if ($docsEnabled) {
                Scramble::registerUiRoute("docs/mobile/$appKey", $appKey);
                Scramble::registerJsonSpecificationRoute("docs/mobile/$appKey.json", $appKey);
            }
        }
    }
}
