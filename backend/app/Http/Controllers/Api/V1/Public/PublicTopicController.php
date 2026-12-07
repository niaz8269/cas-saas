<?php

namespace App\Http\Controllers\Api\V1\Public;

use App\Http\Controllers\Controller;
use App\Services\Seo\MbbsGuide;
use App\Services\Seo\TopicPages;
use Illuminate\Http\JsonResponse;

class PublicTopicController extends Controller
{
    public function __construct(private readonly TopicPages $topics) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->topics->index()]);
    }

    /** The MBBS in China guide: written sections plus the approved universities and their tuition from the catalog. */
    public function mbbsGuide(MbbsGuide $guide): JsonResponse
    {
        return response()->json(['data' => $guide->data()]);
    }

    public function show(string $slug): JsonResponse
    {
        $page = $this->topics->find($slug);
        abort_unless($page, 404);

        return response()->json(['data' => $page]);
    }
}
