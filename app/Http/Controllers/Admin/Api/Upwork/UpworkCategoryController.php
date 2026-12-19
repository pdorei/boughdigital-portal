<?php

namespace App\Http\Controllers\Admin\Api\Upwork;

use App\Http\Controllers\Controller;
use App\Http\Requests\Upwork\UpworkCategoryRequest;
use App\Http\Resources\Upwork\UpworkCategoryResource;
use App\Models\UpworkCategory;
use App\Services\Upwork\UpworkCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UpworkCategoryController extends Controller
{
    public function __construct(private UpworkCategoryService $categories) {}

    public function index(): AnonymousResourceCollection
    {
        $this->authorize('manage-upwork');

        return UpworkCategoryResource::collection($this->categories->list());
    }

    public function store(UpworkCategoryRequest $request): JsonResponse
    {
        $category = $this->categories->create($request->validated(), $request->user());

        return response()->json(['data' => new UpworkCategoryResource($category), 'message' => 'Category added.'], 201);
    }

    public function update(UpworkCategoryRequest $request, UpworkCategory $upworkCategory): JsonResponse
    {
        $category = $this->categories->update($upworkCategory, $request->validated(), $request->user());

        return response()->json(['data' => new UpworkCategoryResource($category), 'message' => 'Category updated.']);
    }

    public function destroy(Request $request, UpworkCategory $upworkCategory): JsonResponse
    {
        $this->authorize('manage-upwork');

        $this->categories->delete($upworkCategory, $request->user());

        return response()->json(['message' => 'Category deleted.']);
    }
}
