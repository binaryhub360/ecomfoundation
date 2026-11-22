<?php

namespace App\Http\Controllers\Api\V2;

use App\Models\City;
use App\Models\Country;
use App\Http\Resources\V2\AddressCollection;
use App\Models\Address;
use App\Http\Resources\V2\CitiesCollection;
use App\Http\Resources\V2\CountriesCollection;
use App\Models\Order;
use App\Models\Upload;
use App\Models\User;
use App\Services\Base64ImageUploadService;
use App\Models\Wishlist;
use Illuminate\Http\Request;
use App\Models\Cart;
use Hash;
use Illuminate\Support\Facades\File;
use Storage;

class ProfileController extends Controller
{
    public function counters()
    {
        return response()->json([
            'cart_item_count' => Cart::where('user_id', auth()->user()->id)->count(),
            'wishlist_item_count' => Wishlist::where('user_id', auth()->user()->id)->count(),
            'order_count' => Order::where('user_id', auth()->user()->id)->count(),
        ]);
    }

    public function update(Request $request)
    {
        $user = User::find(auth()->user()->id);
        if(!$user){
            return response()->json([
                'result' => false,
                'message' => translate("User not found.")
            ]);
        }

        if(isset($request->name)){
            $user->name = $request->name;
        }
        if(isset($request->phone)){
            // Security: phone numbers are login identifiers; they must be unique.
            if (User::where('phone', $request->phone)->where('id', '!=', $user->id)->exists()) {
                return response()->json(['result' => false, 'message' => translate('Phone number already exists')], 422);
            }
            $user->phone = $request->phone;
        }

        // Security (SEC-34): a stolen token could change the password (no
        // current password, no length rule) and every other session stayed
        // valid. The current password is now required (set
        // API_PASSWORD_CHANGE_REQUIRES_CURRENT=false only for old app builds)
        // and all other tokens are revoked after a change.
        $passwordChanged = false;
        if (isset($request->password) && $request->password != "") {
            if (strlen((string) $request->password) < 6) {
                return response()->json(['result' => false, 'message' => translate('Password must be at least 6 characters')], 422);
            }
            if (config('auth.api_password_change_requires_current', true)
                && !Hash::check((string) $request->current_password, $user->password)) {
                return response()->json(['result' => false, 'message' => translate('Current password is incorrect')], 422);
            }
            $user->password = Hash::make($request->password);
            $passwordChanged = true;
        }
        $user->save();

        if ($passwordChanged) {
            $currentTokenId = optional($request->user()->currentAccessToken())->id;
            $user->tokens()->when($currentTokenId, fn ($q) => $q->where('id', '!=', $currentTokenId))->delete();
        }

        return response()->json([
            'result' => true,
            'message' => translate("Profile information updated")
        ]);
    }

    public function update_device_token(Request $request)
    {
        $user = User::find(auth()->user()->id);
        if(!$user){
            return response()->json([
                'result' => false,
                'message' => translate("User not found.")
            ]);
        }

        $user->device_token = $request->device_token;


        $user->save();

        return response()->json([
            'result' => true,
            'message' => translate("device token updated")
        ]);
    }

    public function updateImage(Request $request)
    {
        $user = User::find(auth()->user()->id);
        if(!$user){
            return response()->json([
                'result' => false,
                'message' => translate("User not found."),
                'path' => ""
            ]);
        }

        // Security (SEC-08): see App\Services\Base64ImageUploadService.
        try {
            $upload = app(Base64ImageUploadService::class)->store($user, $request->image, $request->filename);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'result' => false,
                'message' => translate($e->getMessage()),
                'path' => ""
            ]);
        } catch (\Throwable $e) {
            report($e);
            return response()->json([
                'result' => false,
                'message' => translate("File uploading error"),
                'path' => ""
            ]);
        }

        $user->avatar_original = $upload->id;
        $user->save();

        return response()->json([
            'result' => true,
            'message' => translate("Image updated"),
            'path' => uploaded_asset($upload->id)
        ]);
    }

    // not user profile image but any other base 64 image through uploader
    public function imageUpload(Request $request)
    {
        $user = User::find(auth()->user()->id);
        if(!$user){
            return response()->json([
                'result' => false,
                'message' => translate("User not found."),
                'path' => "",
                'upload_id' => 0
            ]);
        }

        // Security (SEC-08): see App\Services\Base64ImageUploadService.
        try {
            $upload = app(Base64ImageUploadService::class)->store($user, $request->image, $request->filename);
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

    public function checkIfPhoneAndEmailAvailable()
    {
        $phone_available = false;
        $email_available = false;
        $phone_available_message = translate("User phone number not found");
        $email_available_message = translate("User email  not found");

        $user = User::find(auth()->user()->id);

        if ($user->phone != null || $user->phone != "") {
            $phone_available = true;
            $phone_available_message = translate("User phone number found");
        }

        if ($user->email != null || $user->email != "") {
            $email_available = true;
            $email_available_message = translate("User email found");
        }
        return response()->json(
            [
                'phone_available' => $phone_available,
                'email_available' => $email_available,
                'phone_available_message' => $phone_available_message,
                'email_available_message' => $email_available_message,
            ]
        );
    }
}
