<?php

namespace App\Services\MeAppApiService\Documentation\Inference;

use Dedoc\Scramble\Infer\Extensions\Event\MethodCallEvent;
use Dedoc\Scramble\Infer\Extensions\MethodReturnTypeExtension;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\PhpDoc;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Illuminate\Database\Eloquent\Model;
use ReflectionMethod;

class ModelScalarListInference implements MethodReturnTypeExtension
{
    public function shouldHandle(ObjectType $type): bool
    {
        return str_starts_with($type->name, 'App\\') && is_subclass_of($type->name, Model::class);
    }

    public function getMethodReturnType(MethodCallEvent $event): ?Type
    {
        $class = $event->instance->name;

        if (!method_exists($class, $event->name)) {
            return null;
        }

        $method = new ReflectionMethod($class, $event->name);

        if (!str_starts_with($method->class, 'App\\') || (string) $method->getReturnType() !== 'array') {
            return null;
        }

        $doc = PhpDoc::parse($method->getDocComment() ?: '/** */');
        $returnType = array_values($doc->getReturnTagValues())[0]->type ?? null;

        if ($doc->getReturnTagValues('@scramble-return') || !in_array((string) $returnType, [
            'list<int>', 'list<string>', 'list<bool>', 'list<float>',
        ], true)) {
            return null;
        }

        return PhpDocTypeHelper::toType($returnType);
    }
}
