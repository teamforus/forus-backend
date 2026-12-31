<?php

namespace App\Http\Controllers\Api\Platform\Organizations\Provider;

use App\Http\Controllers\Controller;
use App\Http\Requests\BaseFormRequest;
use App\Models\Organization;
use App\Support\ProviderChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

class ChecklistController extends Controller
{
    /**
     * @param BaseFormRequest $request
     * @param Organization $organization
     * @throws AuthorizationException
     * @return JsonResponse
     */
    public function show(BaseFormRequest $request, Organization $organization): JsonResponse
    {
        $this->authorize('show', $organization);

        return new JsonResponse([
            'data' => (new ProviderChecklist($organization, $request->identity()))->toArray(),
        ]);
    }
}
