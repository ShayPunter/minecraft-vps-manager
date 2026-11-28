<?php

namespace App\Http\Controllers;

use App\WorldStorage\DirectUploads;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Stands in for the bucket's UploadPart links in testing and e2e (#6093): the route only
 * exists there (routes/web.php). Answers the part's ETag in a header, like S3.
 */
class FakeS3PartController extends Controller
{
    public function __invoke(Request $request, string $token, string $part, DirectUploads $uploads): Response
    {
        $etag = $uploads->storeFakePart($token, (int) $part, $request->getContent());

        abort_if($etag === null, 404);

        return response('', 200, ['ETag' => $etag]);
    }
}
