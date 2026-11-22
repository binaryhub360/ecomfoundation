<?php

namespace App\Http\Controllers\Api\V2;

use App\Http\Resources\V2\UploadedFileCollection;
use App\Models\Upload;
use App\Services\Base64ImageUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Storage;
class FileController extends Controller
{
    public function index(){
        // Security (SEC-23): non-sellers used to receive every upload in the system.
        $all_uploads = Upload::where('user_id', auth()->user()->id);
        

        $all_uploads = $all_uploads->paginate(20)->appends(request()->query());

       return new UploadedFileCollection($all_uploads);

    }

    // any  base 64 image through uploader
    public function imageUpload(Request $request)
    {
        // Security (SEC-08): see App\Services\Base64ImageUploadService.
        try {
            $upload = app(Base64ImageUploadService::class)->store(auth()->user(), $request->image, $request->filename);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'result' => false,
                'message' => translate($e->getMessage()),
                'path' => "",
                'upload_id' => 0
            ]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'result' => false,
                'message' => translate("File uploading error"),
                'path' => "",
                'upload_id' => 0
            ]);
        }

        return response()->json([
            'result' => true,
            'message' => translate("Image updated"),
            'path' => uploaded_asset($upload->id),
            'upload_id' => $upload->id
        ]);
    }
}
