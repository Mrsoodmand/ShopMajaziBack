<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

/* Next.js storefront (frontend/) */
Route::group(['prefix' => 'v1/storefront'], function () {
    Route::get('home', 'Api\StorefrontController@home');
    Route::get('virtual-services', 'Api\StorefrontController@virtualServices');
    Route::get('virtual-numbers', 'Api\StorefrontController@virtualNumbers');
    Route::get('virtual-numbers/offers', 'Api\StorefrontController@virtualNumberOffers');
    Route::get('blog', 'Api\StorefrontController@blog');
    Route::get('blog/{slug}', 'Api\StorefrontController@blogPost');
    Route::post('blog/{slug}/view', 'Api\StorefrontController@blogView')->middleware('throttle:20,1');
    Route::get('virtual-services/{slug}', 'Api\StorefrontController@serviceCategory');
    Route::get('virtual-services/{category}/{slug}', 'Api\StorefrontController@serviceDetail');
    Route::get('accounts', 'Api\StorefrontController@accounts');
    Route::get('accounts/{slug}', 'Api\StorefrontController@account');
    Route::get('verifications', 'Api\StorefrontController@verifications');
    Route::get('verifications/{slug}', 'Api\StorefrontController@verification');
    Route::get('google-voice', 'Api\StorefrontController@googleVoice');
    Route::get('cache-times', 'Api\StorefrontController@cacheTimes'); // admin › Cache: seconds per section (Front/src/lib/backend.ts)
    Route::get('telegram-stars', 'Api\StorefrontController@telegramStars');
    Route::get('apple-id', 'Api\StorefrontController@appleId');
    Route::get('prices', 'Api\StorefrontController@prices');
    Route::get('chat/status', 'Api\ChatController@status'); // whether the storefront shows the assistant (admin switch)
    Route::get('chat/categories', 'Api\ChatController@categories');
    Route::post('chat', 'Api\ChatController@chat')->middleware('throttle:' . config('chatbot.limits.per_minute', 8) . ',1'); // shopping assistant (config/chatbot.php)
    Route::get('picks', 'Api\StorefrontController@picks'); // header menu + home items, cached until the admin saves one
    Route::get('seo', 'Api\StorefrontController@seo');
    // Customer comments (StorefrontCommentController): approved ones to read, new ones wait for the admin.
    Route::get('comments', 'Api\StorefrontCommentController@index');
    Route::post('comments', 'Api\StorefrontCommentController@store')->middleware(['throttle:5,1', 'captcha:comment']);
    Route::get('testimonials', 'Api\StorefrontCommentController@testimonials');
    // The /contact-us form (StorefrontContactController): saved to contact_us and announced on Telegram.
    Route::post('contact', 'Api\StorefrontContactController@store')->middleware(['throttle:5,1', 'captcha:contact']);
    // Captcha for the public forms (App\Services\Captcha): the mode in use, and a new number picture.
    Route::get('captcha', 'Api\StorefrontCaptchaController@config');
    Route::get('captcha/number', 'Api\StorefrontCaptchaController@number')->middleware('throttle:30,1');
});

Route::get('generateZoomMetting', 'ApiController@generateZoomMetting');
Route::get('get-dollar-price', 'ApiController@getDollarPrice');


Route::get('check-failed-numbers', [\App\Http\Controllers\ApiController::class, 'CheckNumbers']);
Route::get('checkSanaie', 'ApiController@checkSanaie');
Route::get('check-sms-pva-price', 'Api\VirtualNumberController@PvaCheckPrice');
Route::get('check-sms-man-price', 'Api\VirtualNumberController@SmsCheckPrice');
Route::get('check-sms-active-price', 'Api\VirtualNumberController@ActiveCheckPrice');
Route::get('check-virtual-number-order-expire', 'Api\VirtualNumberController@CheckVirtualNumberExpire');

Route::get('mailtest', 'Controller@mailtest');
Route::get('update-dollar-price', 'Api\SettingController@GetCurrencyPrice')->middleware('throttle:2,1');
Route::post('sendTelegram/{token}', 'Api\SettingController@SendTelegramMessage');


Route::get('sendToZibal', 'Api\ZibalController@sendToZibal');
Route::get('CheckApi', 'ApiController@CheckApi');
Route::get('mailtest', 'ApiController@mailtest');
Route::get('buyFromSpotPlayer', 'ApiController@buyFromSpotPlayer');
Route::get('ishostingLogin', 'ApiController@ishostingLogin');

// blogs-sitemap / news_map (public GETs that rewrote sitemap files) removed: the sitemaps come from Next.js (Front/src/app/sitemap.ts).
Route::get('newJibitPayment', [\App\Http\Controllers\ApiController::class, 'newJibitPayment']);
Route::get('checkBlogs', [\App\Http\Controllers\ApiController::class, 'checkBlogs']);

Route::group(['prefix' => 'ipsabet'], function () {
    Route::get('checkSuspendIps', 'Api\IpSabetController@checkSuspendIps');
    Route::get('checkFailed', 'Api\IpSabetController@checkFailed');
    Route::get('sendSms', 'Api\IpSabetController@sendSms');

});

Route::group(['prefix' => 'bank-api'],function (){
    Route::get('step-one', 'BankApiController@stepOne');
    Route::get('step-two', 'BankApiController@stepTwo');
    Route::get('step-three', 'BankApiController@stepThree');
    Route::post('step-three', 'BankApiController@stepThree');
    Route::get('step-four', 'BankApiController@checkTransaction');
    Route::post('step-four', 'BankApiController@checkTransaction');
});




// External payment gateway for partner sites (routes/gateway_api.php).
require __DIR__ . '/gateway_api.php';
