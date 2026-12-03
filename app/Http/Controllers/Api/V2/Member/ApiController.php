<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V2\Member;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

use GuzzleHttp\Client;
use App\Helpers\SearchInvoicePdf;
use Illuminate\Support\Facades\Storage;
use pcrov\JsonReader\JsonReader;

use App\Models\BillReport;
use App\Models\circular;
use App\Models\Events;
use App\Models\Contact;
use App\Models\Contactlist;
use App\Models\CookingCategory;
use App\Models\CookingItem;
use App\Models\CookingDaySpecial;
use App\Models\CookingDaySpecialImage;
use App\Models\ContentBlock;
use App\Models\ContentCategory;
use App\Models\ContentPage;
use App\Models\ContentTag;
use App\Models\ClubmanItem;
use App\Models\DeleteAccountRequest;
use App\Models\GeneralSetting;
use App\Models\MustRead;
use App\Models\SpaBookingTracking;
use App\Models\User;
use App\Models\UserDetail;
use App\Models\UserDevice;
use App\Models\Gallery;
use App\Models\OtherFoodItem;
use App\Models\MemberProfileUpdateRequest;
use App\Models\PaymentBill;
use App\Models\PaymentDetail;
use App\Models\Notification;
use App\Models\UserNotification;
use App\Services\ClubmanPaymentPosting;

use Tzsk\Payu\Concerns\Attributes;
use Tzsk\Payu\Concerns\Customer;
use Tzsk\Payu\Concerns\Transaction;
use Tzsk\Payu\Facades\Payu;

use Tzsk\Pay\Models\PayuTransaction;
use App\Notifications\PayUEmailNotification;
// use Notification;

use App\Libraries\CreatorJwt;
use App\Libraries\JWT;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

use App\Helpers\Helper;
use Razorpay\Api\Api;
use Razorpay\Api\Errors\SignatureVerificationError;

use File;
use Response;
use Auth;
use Hash;
use Mail;
use DB;
use DateTime;

date_default_timezone_set("Asia/Kolkata");
class ApiController extends Controller
{
    private function postMobilePaymentToClubman(User $user, string $transactionId, float $amount, string $gateway): bool
    {
        try {
            app(ClubmanPaymentPosting::class)->postAndRecord(
                $transactionId,
                $user->user_code,
                $transactionId,
                $amount,
                $transactionId,
                $gateway . ' payment against outstanding',
                $gateway
            );

            return false;
        } catch (\Throwable $e) {
            Log::error('Clubman Payment Posting Failed (Mobile ' . $gateway . '): ' . $e->getMessage());

            return true;
        }
    }

    /* signin */
    public function signinWithMobile(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['phone', 'device_token'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        // echo $headerData['key'][0];
        // echo '<br>';
        // echo $project_key;
        // echo '<br>';
        // Helper::pr($headerData);
        if ($headerData['key'][0] == $project_key) {
            $phone                      = $requestData['phone'];
            $device_token               = $requestData['device_token'];
            // $checkUser                  = User::where('phone_number_1', '=', $phone)->where('status', '=', 'ACTIVE')->orWhere('status', '=', 'INACTIVE')->first();
            $checkUser = User::where(function ($query) {
                $query->where('status', 'ACTIVE')
                    ->orWhere('status', 'INACTIVE');
            })
                ->where(function ($query) use ($phone) {
                    $query->where('phone_number_1', $phone);
                })
                ->first();
            if ($checkUser) {
                if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                    $mobile_otp = rand(100000, 999999);
                    $postData = [
                        'remember_token'        => $mobile_otp
                    ];
                    User::where('id', '=', $checkUser->id)->update($postData);
                    /* send sms */
                    $message = "Dear%20User%2C%0AOTP%20for%20logging%20in%20to%20the%20CC%26FC%20app%20is%20" . $mobile_otp . ".%20Valid%20for%202%20minutes.";
                    $mobileNo = (($checkUser) ? $checkUser->phone_number_1 : '');
                    // $mobileNo = 8981374267;
                    $this->sendSMS($mobileNo, $message);
                    /* send sms */
                    $mailData                   = [
                        'id'    => $checkUser->id,
                        'email' => $checkUser->email,
                        'phone' => $checkUser->phone_number_1,
                        'otp'   => $mobile_otp,
                    ];
                    /* send email */
                    $generalSettings    = GeneralSetting::find(1);
                    $subject            = $generalSettings->site_name . ' :: OTP For Signin';
                    $message            = view('email-templates.otp', $mailData);
                    // echo $message;die;
                    $this->sendMail($checkUser->email, $subject, $message);
                    /* send email */

                    $apiResponse                        = $mailData;
                    $apiStatus                          = TRUE;
                    $apiMessage                         = 'Please Enter OTP !!!';
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'You Account Is Not Active Yet !!!';
                }
            } else {
                $apiStatus                              = FALSE;
                $apiMessage                             = 'We Don\'t Recognize You !!!';
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function validateOtp(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['phone', 'otp', 'device_token'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $phone                      = $requestData['phone'];
            $otp                        = $requestData['otp'];
            $device_token               = $requestData['device_token'];
            $fcm_token                  = $requestData['fcm_token'];
            $device_type                = $headerData['source'][0];
            // $checkUser                  = User::where('phone_number_1', '=', $phone)->where('status', '=', 'ACTIVE')->orWhere('status', '=', 'INACTIVE')->first();
            $checkUser = User::where(function ($query) {
                $query->where('status', 'ACTIVE')
                    ->orWhere('status', 'INACTIVE');
            })
                ->where(function ($query) use ($phone) {
                    $query->where('phone_number_1', $phone);
                })
                ->first();
            if ($checkUser) {
                if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                    if ($otp == $checkUser->remember_token) {
                        $objOfJwt           = new CreatorJwt();
                        $app_access_token   = $objOfJwt->GenerateToken($checkUser->id, $checkUser->email, $checkUser->phone_number_1);
                        $user_id            = $checkUser->id;
                        $fields             = [
                            'user_id'               => $user_id,
                            'device_type'           => $device_type,
                            'device_token'          => $device_token,
                            'fcm_token'             => $fcm_token,
                            'app_access_token'      => $app_access_token,
                        ];
                        $checkUserTokenExist                  = UserDevice::where('app_access_token', '=', $app_access_token)->first();
                        if (!$checkUserTokenExist) {
                            UserDevice::insert($fields);
                        } else {
                            UserDevice::where('id', '=', $checkUserTokenExist->id)->update($fields);
                        }

                        $apiResponse = [
                            'user_id'               => $user_id,
                            'name'                  => $checkUser->name,
                            'email'                 => $checkUser->email,
                            'phone'                 => $checkUser->phone_number_1,
                            'device_type'           => $device_type,
                            'device_token'          => $device_token,
                            'fcm_token'             => $fcm_token,
                            'app_access_token'      => $app_access_token,
                        ];
                        User::where('id', '=', $checkUser->id)->update(['remember_token' => '']);
                        $apiStatus                          = TRUE;
                        $apiMessage                         = 'SignIn Successfully !!!';
                    } else {
                        $apiStatus                          = FALSE;
                        $apiMessage                         = 'OTP Mismatched !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'You Account Is Not Active Yet !!!';
                }
            } else {
                $apiStatus                              = FALSE;
                $apiMessage                             = 'We Don\'t Recognize You !!!';
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function signInWithPassword(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['email', 'password', 'device_token'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $email                      = $requestData['email'];
            $password                   = $requestData['password'];
            $device_token               = $requestData['device_token'];
            $fcm_token                  = $requestData['fcm_token'];
            $device_type                = $headerData['source'][0];
            // $checkUser                  = User::where('status', '=', 'ACTIVE')->orWhere('status', '=', 'INACTIVE')->where('email', '=', $email)->orWhere('user_code', '=', $email)->first();
            $checkUser = User::where(function ($query) {
                $query->where('status', 'ACTIVE')
                    ->orWhere('status', 'INACTIVE');
            })
                ->where(function ($query) use ($email) {
                    $query->where('email', $email)
                        ->orWhere('user_code', $email);
                })
                ->first();

            if ($checkUser) {
                if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                    if (Hash::check($password, $checkUser->password)) {
                        $objOfJwt           = new CreatorJwt();
                        $app_access_token   = $objOfJwt->GenerateToken($checkUser->id, $checkUser->email, $checkUser->phone_number_1);
                        $user_id            = $checkUser->id;
                        $fields             = [
                            'user_id'               => $user_id,
                            'device_type'           => $device_type,
                            'device_token'          => $device_token,
                            'fcm_token'             => $fcm_token,
                            'app_access_token'      => $app_access_token,
                        ];
                        $checkUserTokenExist                  = UserDevice::where('app_access_token', '=', $app_access_token)->first();
                        if (!$checkUserTokenExist) {
                            UserDevice::insert($fields);
                        } else {
                            UserDevice::where('id', '=', $checkUserTokenExist->id)->update($fields);
                        }

                        $apiResponse = [
                            'user_id'               => $user_id,
                            'name'                  => $checkUser->name,
                            'email'                 => $checkUser->email,
                            'phone'                 => $checkUser->phone_number_1,
                            'device_type'           => $device_type,
                            'device_token'          => $device_token,
                            'fcm_token'             => $fcm_token,
                            'app_access_token'      => $app_access_token,
                        ];
                        $apiStatus                          = TRUE;
                        $apiMessage                         = 'SignIn Successfully !!!';
                    } else {
                        $apiStatus                          = FALSE;
                        $apiMessage                         = 'Invalid Password !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'You Account Is Not Active Yet !!!';
                }
            } else {
                $apiStatus                              = FALSE;
                $apiMessage                             = 'We Don\'t Recognize You !!!';
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* signin */
    /* forgot password */
    public function forgotPassword(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['email', 'member_code'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $email                      = $requestData['email'];
            $member_code                = $requestData['member_code'];
            $checkUser                  = User::where('email', '=', $email)->where('user_code', '=', $member_code)->first();
            if ($checkUser) {
                if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                    // $otp        = rand(100000,999999);
                    $otp        = 123456;
                    $postData   = [
                        'remember_token'        => $otp
                    ];
                    User::where('id', '=', $checkUser->id)->update($postData);
                    $mailData                   = [
                        'id'    => $checkUser->id,
                        'email' => $checkUser->email,
                        'phone' => $checkUser->phone_number_1,
                        'otp'   => $otp,
                    ];
                    /* send email */
                    $generalSettings    = GeneralSetting::find(1);
                    $subject            = $generalSettings->site_name . ' :: OTP For Signin';
                    $message            = view('email-templates.otp', $mailData);
                    // echo $message;die;
                    $this->sendMail($checkUser->email, $subject, $message);
                    /* send email */
                    /* send sms */
                    $message = "Dear%20User%2C%0AOTP%20for%20logging%20in%20to%20the%20CC%26FC%20app%20is%20" . $otp . ".%20Valid%20for%202%20minutes.";
                    $mobileNo = (($checkUser) ? $checkUser->phone_number_1 : '');
                    // $mobileNo = 6289339520;
                    $this->sendSMS($mobileNo, $message);
                    /* send sms */

                    $apiResponse                        = $mailData;
                    $apiStatus                          = TRUE;
                    http_response_code(200);
                    $apiMessage                         = 'OTP Sent To Email & Mobile For Validation !!!';
                    $apiExtraField                      = 'response_code';
                    $apiExtraData                       = http_response_code();
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'You Account Is Not Active Yet !!!';
                }
            } else {
                $apiStatus                              = FALSE;
                $apiMessage                             = 'We Don\'t Recognize You !!!';
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function verifyOtp(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['id', 'otp'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $id                         = $requestData['id'];
            $otp                        = $requestData['otp'];
            $checkUser                  = User::where('id', '=', $id)->first();
            if ($checkUser) {
                if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                    if ($otp == $checkUser->remember_token) {
                        $apiResponse = [
                            'id'                    => $id,
                            'name'                  => $checkUser->name,
                            'email'                 => $checkUser->email,
                            'phone'                 => $checkUser->phone_number_1
                        ];
                        User::where('id', '=', $id)->update(['remember_token' => '']);
                        $apiStatus                          = TRUE;
                        $apiMessage                         = 'OTP Verified Successfully !!!';
                    } else {
                        $apiStatus                          = FALSE;
                        $apiMessage                         = 'OTP Mismatched !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'You Account Is Not Active Yet !!!';
                }
            } else {
                $apiStatus                              = FALSE;
                $apiMessage                             = 'We Don\'t Recognize You !!!';
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function resendOtp(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['id'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $id                         = $requestData['id'];
            $checkUser                  = User::where('id', '=', $id)->first();
            if ($checkUser) {
                if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                    // $otp        = rand(100000,999999);
                    $otp        = 123456;
                    $postData   = [
                        'remember_token'        => $otp
                    ];
                    User::where('id', '=', $checkUser->id)->update($postData);
                    $mailData                   = [
                        'id'    => $checkUser->id,
                        'email' => $checkUser->email,
                        'phone' => $checkUser->phone_number_1,
                        'otp'   => $otp,
                    ];
                    /* send email */
                    $generalSettings    = GeneralSetting::find(1);
                    $subject            = $generalSettings->site_name . ' :: OTP For Signin';
                    $message            = view('email-templates.otp', $mailData);
                    // echo $message;die;
                    $this->sendMail($checkUser->email, $subject, $message);
                    /* send email */
                    /* send sms */
                    $message = "Dear%20User%2C%0AOTP%20for%20logging%20in%20to%20the%20CC%26FC%20app%20is%20" . $otp . ".%20Valid%20for%202%20minutes.";
                    $mobileNo = (($checkUser) ? $checkUser->phone_number_1 : '');
                    // $mobileNo = 6289339520;
                    $this->sendSMS($mobileNo, $message);
                    /* send sms */

                    $apiResponse                        = $mailData;
                    $apiStatus                          = TRUE;
                    http_response_code(200);
                    $apiMessage                         = 'OTP Resend Successfully For Validation !!!';
                    $apiExtraField                      = 'response_code';
                    $apiExtraData                       = http_response_code();
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'You Account Is Not Active Yet !!!';
                }
            } else {
                $apiStatus                              = FALSE;
                $apiMessage                             = 'We Don\'t Recognize You !!!';
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function resetPassword(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['id', 'password', 'confirm_password'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $id                         = $requestData['id'];
            $password                   = $requestData['password'];
            $confirm_password           = $requestData['confirm_password'];
            $checkUser                  = User::where('id', '=', $id)->first();
            if ($checkUser) {
                if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                    if ($requestData['password'] == $requestData['confirm_password']) {
                        if (Hash::check($password, $checkUser->password)) {
                            $apiStatus          = FALSE;
                            http_response_code(404);
                            $apiMessage         = 'Password Can\'t Be Same With Existing Password !!!';
                            $apiExtraField      = 'response_code';
                        } else {
                            $fields = [
                                'password'            => Hash::make($password)
                            ];
                            User::where('id', '=', $id)->update($fields);

                            $mailData        = [
                                'id'                => $checkUser->id,
                                'name'              => $checkUser->name,
                                'email'             => $checkUser->email
                            ];

                            // $subject                    = 'CCFC :: Reset Password';
                            // $message                    = view('email-template/change-password',$mailData);
                            // // echo $message;die;
                            // $this->sendMail($getUser->email, $subject, $message);

                            $apiStatus                          = TRUE;
                            http_response_code(200);
                            $apiMessage                         = 'Password Reset Successfully !!!';
                            $apiExtraField                      = 'response_code';
                            $apiExtraData                       = http_response_code();
                        }
                    } else {
                        $apiStatus          = FALSE;
                        http_response_code(404);
                        $apiMessage         = 'Password & Confirm Password Not Matched !!!';
                        $apiExtraField      = 'response_code';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'You Account Is Not Active Yet !!!';
                }
            } else {
                $apiStatus                              = FALSE;
                $apiMessage                             = 'We Don\'t Recognize You !!!';
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* forgot password */
    /* after login */
    /* logout */
    public function logOut(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        UserDevice::where('app_access_token', '=', $app_access_token)->delete();

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Signout Successfully !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* logout */
    /* dashboard */
    public function dashboard(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $getUserDetail                  = UserDetail::select('member_image')->where('user_code_id', '=', $uId)->first();
                        $profileImage       = '';
                        if ($getUserDetail) {
                            if ($getUserDetail->member_image != '') {
                                $profileImage       = 'data:image/png;base64,' . $getUserDetail->member_image;
                            }
                        }
                        $apiResponse        = [
                            'user_code'                             => $checkUser->user_code,
                            'name'                                  => $checkUser->name,
                            'phone'                                 => $checkUser->phone_number_1,
                            'email'                                 => $checkUser->email,
                            'profile_image'                         => $profileImage
                        ];
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* dashboard */
    /* get profile */
    public function getProfile(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $getUserDetail                  = UserDetail::where('user_code_id', '=', $uId)->first();
                        $profileImage       = '';
                        if ($getUserDetail) {
                            if ($getUserDetail->member_image != '') {
                                $profileImage       = 'data:image/png;base64,' . $getUserDetail->member_image;
                            }
                        }
                        $generalSetting = GeneralSetting::first();
                        $apiResponse        = [
                            // 'notification_unread_count'                 => $notification_unread_count,
                            'member'        => [
                                'user_code'                             => $checkUser->user_code,
                                'name'                                  => $checkUser->name,
                                'phone'                                 => $checkUser->phone_number_1,
                                'email'                                 => $checkUser->email,
                                'profile_image'                         => $profileImage,
                                'member_type'                           => (($getUserDetail) ? $getUserDetail->member_type : ''),
                                'date_of_birth'                         => (($getUserDetail) ? date_format(date_create($getUserDetail->date_of_birth), "d-m-Y") : ''),
                                'member_since'                          => (($getUserDetail) ? date_format(date_create($getUserDetail->member_since), "d-m-Y") : ''),
                                'sex'                                   => (($getUserDetail) ? $getUserDetail->sex : ''),
                                'phone_1'                               => (($getUserDetail) ? $getUserDetail->phone_1 : ''),
                                'phone_2'                               => (($getUserDetail) ? $getUserDetail->phone_2 : ''),
                                'phone_3'                               => (($getUserDetail) ? $getUserDetail->mobile_no : ''),
                                'address'                               => (($getUserDetail) ? $getUserDetail->address_1 . ' ' . $getUserDetail->address_2 . ' ' . $getUserDetail->address_3 : ''),
                                'city'                                  => (($getUserDetail) ? (($getUserDetail->city != '') ? $getUserDetail->city : '') : ''),
                                'state'                                 => (($getUserDetail) ? (($getUserDetail->state != '') ? $getUserDetail->state : '') : ''),
                                'pin'                                   => (($getUserDetail) ? (($getUserDetail->pin != '') ? $getUserDetail->pin : '') : ''),
                                'status'                                => $checkUser->status,
                            ],
                            'spouse'        => [
                                'name'                                  => (($getUserDetail) ? $getUserDetail->spouse_name : ''),
                                'dob'                                   => (($getUserDetail) ? (($getUserDetail->spouse_dob != '') ? date_format(date_create($getUserDetail->spouse_dob), "d-m-Y") : '') : ''),
                                'sex'                                   => (($getUserDetail) ? $getUserDetail->spouse_sex : ''),
                                'phone_1'                               => (($getUserDetail) ? $getUserDetail->spouse_phone_1 : ''),
                                'phone_2'                               => (($getUserDetail) ? $getUserDetail->spouse_phone_2 : ''),
                                'phone_3'                               => (($getUserDetail) ? $getUserDetail->spouse_mobile_no : ''),
                                'email'                                 => (($getUserDetail) ? $getUserDetail->spouse_email : ''),
                                'profession'                            => (($getUserDetail) ? $getUserDetail->spouse_business_profession : ''),
                                'category'                              => (($getUserDetail) ? $getUserDetail->spouse_business_category : ''),
                            ],
                            'children1'     => [
                                'name'                                  => (($getUserDetail) ? $getUserDetail->children1_name : ''),
                                'dob'                                   => (($getUserDetail) ? (($getUserDetail->children1_dob != '') ? date_format(date_create($getUserDetail->children1_dob), "d-m-Y") : '') : ''),
                                'sex'                                   => (($getUserDetail) ? $getUserDetail->children1_sex : ''),
                                'phone_1'                               => (($getUserDetail) ? $getUserDetail->children1_phone1 : ''),
                                'phone_2'                               => (($getUserDetail) ? $getUserDetail->children1_phone2 : ''),
                                'phone_3'                               => (($getUserDetail) ? $getUserDetail->children1_mobileno : ''),
                            ],
                            'children2'     => [
                                'name'                                  => (($getUserDetail) ? $getUserDetail->children2_name : ''),
                                'dob'                                   => (($getUserDetail) ? (($getUserDetail->children2_dob != '') ? date_format(date_create($getUserDetail->children2_dob), "d-m-Y") : '') : ''),
                                'sex'                                   => (($getUserDetail) ? $getUserDetail->children2_sex : ''),
                                'phone_1'                               => (($getUserDetail) ? $getUserDetail->children2_phone1 : ''),
                                'phone_2'                               => (($getUserDetail) ? $getUserDetail->children2_phone2 : ''),
                                'phone_3'                               => (($getUserDetail) ? $getUserDetail->children2_mobileno : ''),
                            ],
                            'children3'     => [
                                'name'                                  => (($getUserDetail) ? $getUserDetail->children3_name : ''),
                                'dob'                                   => (($getUserDetail) ? (($getUserDetail->children3_dob != '') ? date_format(date_create($getUserDetail->children3_dob), "d-m-Y") : '') : ''),
                                'sex'                                   => (($getUserDetail) ? $getUserDetail->children3_sex : ''),
                                'phone_1'                               => (($getUserDetail) ? $getUserDetail->children3_phone1 : ''),
                                'phone_2'                               => (($getUserDetail) ? $getUserDetail->children3_phone2 : ''),
                                'phone_3'                               => (($getUserDetail) ? $getUserDetail->children3_mobileno : ''),
                            ],
                            'is_update_profile_request' => $generalSetting->is_update_profile_request
                        ];
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* get profile */
    /* my card */
    public function myCard(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $getUserDetail                  = UserDetail::select('member_image')->where('user_code_id', '=', $uId)->first();
                        $profileImage       = '';
                        if ($getUserDetail) {
                            if ($getUserDetail->member_image != '') {
                                $profileImage       = 'data:image/png;base64,' . $getUserDetail->member_image;
                            }
                        }

                        $options = new QROptions(
                            [
                                'eccLevel' => QRCode::ECC_L,
                                'outputType' => QRCode::OUTPUT_IMAGE_PNG,
                                'version' => 5,
                            ]
                        );

                        // $token = "5tdpn6yeoycRKbWd0311m1B5S-ZKMfU2syAD50kiquOX20GbmXF89Z1-vvsN01WTAIRWHdRESd8nRWZJrC7xuHkClh63BPg1PCpZHKpDOjmtvgJL8ErYrup7PLG2LZHkbjDh6bFb54VyUsvZm4OzzIPI9QVKhTf2ui5Pmd8CzHJZUK-4Jd-aOmQFfhuertA5KuIRrNdHTzA7w1hEYHO9Hq9J_pkME7BhNpjWp44Z3R2YeLuQbskl_rMypzLj5icdoPWgCsxA1bU9iGo5x3heaP8lHliiSx3SeeYpBMe22DRaarXJYc5pxFJ1tuEKDoxn";
                        $url            = "https://ccfcmemberdata.in/Api/CardInfo/POST?mcode=" . $checkUser->user_code;;
                        $postData       = ['mcode' => $checkUser->user_code];
                        $response       = $this->makeCurlRequest($url, $postData);
                        $qrcodes        = $this->getClubmanResponseData($response);

                        // $url = "https://ccfcmemberdata.in/Api/CardInfo/POST?mcode=" . $checkUser->user_code;
                        // $curl = curl_init($url);
                        // curl_setopt($curl, CURLOPT_URL, $url);
                        // curl_setopt($curl, CURLOPT_POST, true);
                        // curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                        // $headers = array(
                        //    "Authorization: Bearer 5tdpn6yeoycRKbWd0311m1B5S-ZKMfU2syAD50kiquOX20GbmXF89Z1-vvsN01WTAIRWHdRESd8nRWZJrC7xuHkClh63BPg1PCpZHKpDOjmtvgJL8ErYrup7PLG2LZHkbjDh6bFb54VyUsvZm4OzzIPI9QVKhTf2ui5Pmd8CzHJZUK-4Jd-aOmQFfhuertA5KuIRrNdHTzA7w1hEYHO9Hq9J_pkME7BhNpjWp44Z3R2YeLuQbskl_rMypzLj5icdoPWgCsxA1bU9iGo5x3heaP8lHliiSx3SeeYpBMe22DRaarXJYc5pxFJ1tuEKDoxn",
                        //    "Content-Type: application/json",
                        //    "Content-Length: 0",
                        // );
                        // curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
                        // //for debug only!
                        // curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
                        // curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);

                        // $resp = curl_exec($curl);
                        // $qrcodes = json_decode($resp, true)['data'];

                        $SIXTEEN_DIGIT_CODE = '';
                        if ($qrcodes) {
                            $SIXTEEN_DIGIT_CODE = $qrcodes[0]['16_DIGIT_CODE'];
                            $qrcode             = (new QRCode($options))->render($SIXTEEN_DIGIT_CODE);
                            $qrcode_image       = $qrcode;
                            $apiResponse        = [
                                'user_code'                             => $checkUser->user_code,
                                'name'                                  => $checkUser->name,
                                'phone'                                 => $checkUser->phone_number_1,
                                'email'                                 => $checkUser->email,
                                '16_DIGIT_CODE'                         => $SIXTEEN_DIGIT_CODE,
                                'qrcode_image'                          => $qrcode_image,
                                'profile_image'                         => $profileImage
                            ];
                        }
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* my card */
    /* get contact us */
    public function getContactUs(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $generalSettings    = GeneralSetting::find(1);
                        $depatments         = [];
                        $contactlists       = Contactlist::all();
                        if ($contactlists) {
                            foreach ($contactlists as $contactlist) {
                                $depatments[]         = [
                                    'label' => $contactlist->department_name,
                                    'value' => $contactlist->department_email . '/' . $contactlist->department_name
                                ];
                            }
                        }
                        $apiResponse        = [
                            'site_name'                             => $generalSettings->site_name,
                            'site_phone'                            => $generalSettings->site_phone,
                            'site_mail'                             => $generalSettings->site_mail,
                            'site_address'                          => $generalSettings->site_address,
                            'site_timings'                          => $generalSettings->site_timings,
                            'depatments'                            => $depatments,
                        ];
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* get contact us */
    /* post contact us */
    public function submitContactUs(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['department', 'name', 'email', 'phone', 'message'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);

            $department                 = $requestData['department'];
            $name                       = $requestData['name'];
            $postemail                  = $requestData['email'];
            $phone                      = $requestData['phone'];
            $subject                    = "New enquiry from the website";
            $message                    = $requestData['message'];
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $postData           = [
                            'name'          => $name,
                            'email'         => $postemail,
                            'phone'         => $phone,
                            'message'       => $message,
                            'created_at'    => date('Y-m-d H:i:s'),
                            'updated_at'    => date('Y-m-d H:i:s'),
                        ];
                        Contact::insert($postData);

                        /* mail send */
                        //  Send mail to admin
                        // \Mail::send('contactMail', array(
                        //     'name'          => $name,
                        //     'email'         => $postemail,
                        //     'phone'         => $phone,
                        //     'subject'       => $subject,
                        //     'description'   => $message,
                        // ), function ($message) use ($request) {
                        //     $message->from('ccfcsecretary@ccfc1792.com');
                        //     $departments        = [];
                        //     $departments        = explode("/", $department);
                        //     $senderEmail        = $departments[0];
                        //     $senderName         = $departments[1];
                        //     $message->to('subhomoy@keylines.net', 'Admin')->subject($subject);
                        //     // $message->to($senderEmail, $senderName)->subject($subject);
                        // });
                        $departments        = explode("/", $department);
                        $senderEmail        = $departments[0];
                        $senderName         = $departments[1];
                        // $this->sendMail('subhomoy@keylines.net', $senderEmail, $senderName, $subject, $message);
                        /* mail send */
                        $mailData                   = [
                            'name'          => $name,
                            'email'         => $postemail,
                            'phone'         => $phone,
                            'message'       => $message,
                            'department'    => $senderName,
                        ];
                        /* send email */
                        $generalSettings    = GeneralSetting::find(1);
                        $subject            = $generalSettings->site_name . ' :: Contact Enquiry';
                        $message            = view('email-templates.contact-us', $mailData);
                        // echo $message;die;
                        $this->sendMail($senderEmail, $subject, $message);
                        /* send email */

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Contact Form Submit Successfully !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* post contact us */
    /* whats cooking */
    public function whatsCooking(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['for_cat'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            $for_cat                    = $requestData['for_cat'];
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $item_complete_list  = [];
                        if ($for_cat == 'CLUB KITCHEN') {
                            $itemGroups      = DB::table('clubman_items')->select('GROUPNAME')->where('CATEGORY', '=', 'FOOD')->where('GROUPNAME', '!=', 'DON GIOVANNIE')->where('SUBGROUP', '!=', 'RESTURANT')->distinct('GROUPNAME')->orderBy('GROUPNAME', 'ASC')->get();
                            // Helper::pr($itemGroups);
                            if ($itemGroups) {
                                foreach ($itemGroups as $itemGroup) {
                                    $SUBGROUPS          = [];
                                    $itemSubGroups      = DB::table('clubman_items')->select('SUBGROUP')->where('CATEGORY', '=', 'FOOD')->where('GROUPNAME', '=', $itemGroup->GROUPNAME)->distinct('SUBGROUP')->orderBy('SUBGROUP', 'ASC')->get();
                                    if ($itemSubGroups) {
                                        foreach ($itemSubGroups as $itemSubGroup) {
                                            $ITEMS = [];
                                            $items = ClubmanItem::select('ITEMNAME', 'RATE', 'TAX', 'AMOUNT')->where('CATEGORY', '=', 'FOOD')->where('GROUPNAME', '=', $itemGroup->GROUPNAME)->where('SUBGROUP', '=', $itemSubGroup->SUBGROUP)->orderBy('ITEMNAME', 'ASC')->get();
                                            if ($items) {
                                                foreach ($items as $item) {
                                                    $ITEMS[] = [
                                                        'ITEMNAME'  => $item->ITEMNAME,
                                                        'RATE'      => number_format((float)$item->RATE, 2),
                                                        'TAX'       => number_format((float)$item->TAX, 2),
                                                        'AMOUNT'    => number_format((float)$item->AMOUNT, 2)
                                                    ];
                                                }
                                            }
                                            $SUBGROUPS[]          = [
                                                'SUBGROUP'  => $itemSubGroup->SUBGROUP,
                                                'ITEMS'     => $ITEMS
                                            ];
                                        }
                                    }
                                    $item_complete_list[]        = [
                                        'GROUPNAME' => $itemGroup->GROUPNAME,
                                        'SUBGROUP'  => $SUBGROUPS
                                    ];
                                }
                            }
                        } elseif ($for_cat == 'RESTAURANT') {
                            $itemGroups      = DB::table('clubman_items')->select('GROUPNAME')->where('CATEGORY', '=', 'FOOD')->where('SUBGROUP', '=', 'RESTURANT')->distinct('GROUPNAME')->orderBy('GROUPNAME', 'ASC')->get();
                            if ($itemGroups) {
                                foreach ($itemGroups as $itemGroup) {
                                    $SUBGROUPS          = [];
                                    $itemSubGroups      = DB::table('clubman_items')->select('SUBGROUP')->where('CATEGORY', '=', 'FOOD')->where('GROUPNAME', '=', $itemGroup->GROUPNAME)->distinct('SUBGROUP')->orderBy('SUBGROUP', 'ASC')->get();
                                    if ($itemSubGroups) {
                                        foreach ($itemSubGroups as $itemSubGroup) {
                                            $ITEMS = [];
                                            $items = ClubmanItem::select('ITEMNAME', 'RATE', 'TAX', 'AMOUNT')->where('CATEGORY', '=', 'FOOD')->where('GROUPNAME', '=', $itemGroup->GROUPNAME)->where('SUBGROUP', '=', $itemSubGroup->SUBGROUP)->orderBy('ITEMNAME', 'ASC')->get();
                                            if ($items) {
                                                foreach ($items as $item) {
                                                    $ITEMS[] = [
                                                        'ITEMNAME'  => $item->ITEMNAME,
                                                        'RATE'      => number_format((float)$item->RATE, 2),
                                                        'TAX'       => number_format((float)$item->TAX, 2),
                                                        'AMOUNT'    => number_format((float)$item->AMOUNT, 2)
                                                    ];
                                                }
                                            }
                                            $SUBGROUPS[]          = [
                                                'SUBGROUP'  => $itemSubGroup->SUBGROUP,
                                                'ITEMS'     => $ITEMS
                                            ];
                                        }
                                    }
                                    $item_complete_list[]        = [
                                        // 'GROUPNAME' => $itemGroup->GROUPNAME,
                                        'GROUPNAME' => 'ITEMS',
                                        'SUBGROUP'  => $SUBGROUPS
                                    ];
                                }
                            }
                        } elseif ($for_cat == 'BEVERAGE') {
                            $itemGroups      = DB::table('clubman_items')->select('GROUPNAME')->where('CATEGORY', '=', 'BEVERAGE')->distinct('GROUPNAME')->orderBy('GROUPNAME', 'ASC')->get();
                            if ($itemGroups) {
                                foreach ($itemGroups as $itemGroup) {
                                    $SUBGROUPS          = [];
                                    $itemSubGroups      = DB::table('clubman_items')->select('SUBGROUP')->where('CATEGORY', '=', 'BEVERAGE')->where('GROUPNAME', '=', $itemGroup->GROUPNAME)->distinct('SUBGROUP')->orderBy('SUBGROUP', 'ASC')->get();
                                    if ($itemSubGroups) {
                                        foreach ($itemSubGroups as $itemSubGroup) {
                                            $ITEMS = [];
                                            $items = ClubmanItem::select('ITEMNAME', 'RATE', 'TAX', 'AMOUNT')->where('CATEGORY', '=', 'BEVERAGE')->where('GROUPNAME', '=', $itemGroup->GROUPNAME)->where('SUBGROUP', '=', $itemSubGroup->SUBGROUP)->orderBy('ITEMNAME', 'ASC')->get();
                                            if ($items) {
                                                foreach ($items as $item) {
                                                    $ITEMS[] = [
                                                        'ITEMNAME'  => $item->ITEMNAME,
                                                        'RATE'      => number_format((float)$item->RATE, 2),
                                                        'TAX'       => number_format((float)$item->TAX, 2),
                                                        'AMOUNT'    => number_format((float)$item->AMOUNT, 2)
                                                    ];
                                                }
                                            }
                                            $SUBGROUPS[]          = [
                                                'SUBGROUP'  => $itemSubGroup->SUBGROUP,
                                                'ITEMS'     => $ITEMS
                                            ];
                                        }
                                        
                                    }
                                    $item_complete_list[]        = [
                                        'GROUPNAME' => (($itemGroup->GROUPNAME != '') ? $itemGroup->GROUPNAME : 'ITEMS'),
                                        'SUBGROUP'  => $SUBGROUPS
                                    ];
                                }
                            }
                        } elseif ($for_cat == 'OTHER FOOD') {
                            $currentDate        = date('Y-m-d');
                            $otherFoodItems         = OtherFoodItem::select('name', 'food_image')->where('status', '=', 1)->where('validity', '>=', $currentDate)->orderBy('id', 'DESC')->get();
                            /* notification read & count */
                            $notificationIds = Notification::select('id')->where('type', '=', 'outsideitem')->get();
                            if ($notificationIds) {
                                foreach ($notificationIds as $notificationId) {
                                    UserNotification::where('user_id', '=', $uId)->where('notification_id', '=', $notificationId->id)->update(['status' => 1]);
                                }
                            }
                            /* notification read & count */
                            if ($otherFoodItems) {
                                foreach ($otherFoodItems as $otherFoodItem) {
                                    $item_complete_list[]        = [
                                        'name'          => $otherFoodItem->name,
                                        'food_image'    => env('UPLOADS_URL') . $otherFoodItem->food_image
                                    ];
                                }
                            }
                        }
                        $apiResponse        = $item_complete_list;
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* whats cooking */
    /* static pages */
    public function staticPages(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['page_slug'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);

            $page_slug                    = $requestData['page_slug'];
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {

                        $staticPage       = DB::table('content_category_content_page')
                            ->select('content_categories.name as category_name', 'content_pages.title', 'content_pages.page_text')
                            ->join('content_categories', 'content_categories.id', '=', 'content_category_content_page.content_category_id')
                            ->join('content_pages', 'content_pages.id', '=', 'content_category_content_page.content_page_id')
                            ->where(['content_categories.slug' => $page_slug])
                            ->first();
                        if ($staticPage) {
                            $apiResponse    = [
                                'category_name' => $staticPage->category_name,
                                'title'         => $staticPage->title,
                                'page_text'     => $staticPage->page_text,
                            ];
                        }

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* static pages */
    /* change password */
    public function changePassword(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['old_password', 'new_password', 'confirm_password'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);

            $old_password                    = $requestData['old_password'];
            $new_password                    = $requestData['new_password'];
            $confirm_password                = $requestData['confirm_password'];
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        if ($new_password == $confirm_password) {
                            if (Hash::check($old_password, $checkUser->password)) {
                                if ($old_password != $new_password) {
                                    $fields = [
                                        'password'            => Hash::make($new_password)
                                    ];
                                    User::where('id', '=', $uId)->update($fields);

                                    $apiStatus          = TRUE;
                                    http_response_code(200);
                                    $apiMessage         = 'Password Updated Successfully !!!';
                                    $apiExtraField      = 'response_code';
                                    $apiExtraData       = http_response_code();
                                } else {
                                    $apiStatus                              = FALSE;
                                    $apiMessage                             = 'New Password Can\'t Be Same With Existing Password !!!';
                                }
                            } else {
                                $apiStatus                              = FALSE;
                                $apiMessage                             = 'Old Password Is Incorrect !!!';
                            }
                        } else {
                            $apiStatus                              = FALSE;
                            $apiMessage                             = 'New & Confirm Password Does Not Matched !!!';
                        }
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* change password */
    /* delete account */
    public function deleteAccount(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $postData = [
                            'user_type'             => 'user',
                            'entity_name'           => $checkUser->name,
                            'email'                 => $checkUser->email,
                            'is_email_verify'       => 1,
                            'phone'                 => $checkUser->phone_number_1,
                            'is_phone_verify'       => 1,
                            'comments'              => "",
                        ];
                        DeleteAccountRequest::insert($postData);

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Delete Account Request Submitted Successfully. Wait For Admin Approval !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* delete account */
    /* facility */
    public function spaBooking(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $generalSettings    = GeneralSetting::find(1);
                        $staticPage         = DB::table('content_category_content_page')
                            ->select('content_categories.name as category_name', 'content_pages.title', 'content_pages.page_text')
                            ->join('content_categories', 'content_categories.id', '=', 'content_category_content_page.content_category_id')
                            ->join('content_pages', 'content_pages.id', '=', 'content_category_content_page.content_page_id')
                            ->where(['content_categories.slug' => 'day spa'])
                            ->first();
                        if ($staticPage) {
                            $apiResponse    = [
                                'category_name'     => $staticPage->category_name,
                                'title'             => $staticPage->title,
                                'page_text'         => $staticPage->page_text,
                                'spa_booking'       => [
                                    'days'      => $generalSettings->spa_booking_days,
                                    'timings'   => $generalSettings->spa_booking_timings,
                                    'phone'     => $generalSettings->spa_booking_phone,
                                ]
                            ];
                        }

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function facility(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['facility_type'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token               = $headerData['authorization'][0];
            $getTokenValue                  = $this->tokenAuth($app_access_token);
            $facility_type                  = $requestData['facility_type'];
            // Helper::pr($requestData);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $generalSettings    = GeneralSetting::find(1);

                        if ($facility_type == 'SPA') {
                            $staticPage         = DB::table('content_category_content_page')
                                ->select('content_categories.name as category_name', 'content_pages.title', 'content_pages.page_text')
                                ->join('content_categories', 'content_categories.id', '=', 'content_category_content_page.content_category_id')
                                ->join('content_pages', 'content_pages.id', '=', 'content_category_content_page.content_page_id')
                                ->where(['content_categories.slug' => 'day spa'])
                                ->first();

                            if ($staticPage) {
                                $gallery        = Gallery::find(39);
                                $sideImages     = [];
                                if ($gallery) {
                                    $model_id = $gallery->id;
                                    $getImages = DB::table('media')->select('id', 'file_name')->where(['model_id' => $model_id, 'model_type' => 'App\Models\Gallery'])->get();
                                    if ($getImages) {
                                        foreach ($getImages as $getImage) {
                                            $sideImages[]     = url('/storage/' . $getImage->id . '/' . $getImage->file_name);
                                        }
                                    }
                                }
                                $apiResponse    = [
                                    'category_name'     => $staticPage->category_name,
                                    'title'             => $staticPage->title,
                                    'page_text'         => $staticPage->page_text,
                                    'is_call_button'    => 1,
                                    'side_images'       => $sideImages,
                                    'booking'           => [
                                        'days'              => $generalSettings->spa_booking_days,
                                        'timings'           => $generalSettings->spa_booking_timings,
                                        'phone1'            => $generalSettings->spa_booking_phone,
                                        'phone2'            => '',
                                    ]
                                ];
                            }
                        } elseif ($facility_type == 'GYM') {
                            $staticPage         = DB::table('content_category_content_page')
                                ->select('content_categories.name as category_name', 'content_pages.title', 'content_pages.page_text')
                                ->join('content_categories', 'content_categories.id', '=', 'content_category_content_page.content_category_id')
                                ->join('content_pages', 'content_pages.id', '=', 'content_category_content_page.content_page_id')
                                ->where(['content_categories.slug' => 'gymming rejuvenated'])
                                ->first();
                            $contentBlock    = ContentBlock::find(4);
                            if ($staticPage) {
                                $gallery        = Gallery::find(9);
                                $sideImages     = [];
                                if ($gallery) {
                                    $model_id = $gallery->id;
                                    $getImages = DB::table('media')->select('id', 'file_name')->where(['model_id' => $model_id, 'model_type' => 'App\Models\Gallery'])->get();
                                    if ($getImages) {
                                        foreach ($getImages as $getImage) {
                                            $sideImages[]     = url('/storage/' . $getImage->id . '/' . $getImage->file_name);
                                        }
                                    }
                                }
                                $apiResponse    = [
                                    'category_name'     => $staticPage->category_name,
                                    'title'             => $staticPage->title,
                                    'page_text'         => $staticPage->page_text,
                                    'is_call_button'    => 1,
                                    'side_images'       => $sideImages,
                                    'booking'           => [
                                        'timings'           => (($contentBlock) ? $contentBlock->body : ''),
                                        'phone1'            => $generalSettings->gym_booking_phone1,
                                        'phone2'            => $generalSettings->gym_booking_phone2,
                                    ]
                                ];
                            }
                        } elseif ($facility_type == 'SWIMMING') {
                            $staticPage         = DB::table('content_category_content_page')
                                ->select('content_categories.name as category_name', 'content_pages.title', 'content_pages.page_text')
                                ->join('content_categories', 'content_categories.id', '=', 'content_category_content_page.content_category_id')
                                ->join('content_pages', 'content_pages.id', '=', 'content_category_content_page.content_page_id')
                                ->where(['content_categories.slug' => 'swimming pool'])
                                ->first();
                            $contentBlock    = ContentBlock::find(7);
                            if ($staticPage) {
                                $gallery        = Gallery::find(12);
                                $sideImages     = [];
                                if ($gallery) {
                                    $model_id = $gallery->id;
                                    $getImages = DB::table('media')->select('id', 'file_name')->where(['model_id' => $model_id, 'model_type' => 'App\Models\Gallery'])->get();
                                    if ($getImages) {
                                        foreach ($getImages as $getImage) {
                                            $sideImages[]     = url('/storage/' . $getImage->id . '/' . $getImage->file_name);
                                        }
                                    }
                                }
                                $apiResponse    = [
                                    'category_name'     => $staticPage->category_name,
                                    'title'             => $staticPage->title,
                                    'page_text'         => $staticPage->page_text,
                                    'is_call_button'    => 0,
                                    'side_images'       => $sideImages,
                                    'booking'           => [
                                        'timings'           => (($contentBlock) ? $contentBlock->body : ''),
                                        'phone1'            => '',
                                        'phone2'            => '',
                                    ]
                                ];
                            }
                        } elseif ($facility_type == 'TENNIS') {
                            $staticPage         = DB::table('content_category_content_page')
                                ->select('content_categories.name as category_name', 'content_pages.title', 'content_pages.page_text')
                                ->join('content_categories', 'content_categories.id', '=', 'content_category_content_page.content_category_id')
                                ->join('content_pages', 'content_pages.id', '=', 'content_category_content_page.content_page_id')
                                ->where(['content_categories.slug' => 'tennis'])
                                ->first();
                            $contentBlock    = ContentBlock::find(12);
                            if ($staticPage) {
                                $gallery        = Gallery::find(40);
                                $sideImages     = [];
                                if ($gallery) {
                                    $model_id = $gallery->id;
                                    $getImages = DB::table('media')->select('id', 'file_name')->where(['model_id' => $model_id, 'model_type' => 'App\Models\Gallery'])->get();
                                    if ($getImages) {
                                        foreach ($getImages as $getImage) {
                                            $sideImages[]     = url('/storage/' . $getImage->id . '/' . $getImage->file_name);
                                        }
                                    }
                                }
                                $apiResponse    = [
                                    'category_name'     => $staticPage->category_name,
                                    'title'             => $staticPage->title,
                                    'page_text'         => $staticPage->page_text,
                                    'is_call_button'    => 0,
                                    'side_images'       => $sideImages,
                                    'booking'           => [
                                        'timings'           => (($contentBlock) ? $contentBlock->body : ''),
                                        'phone1'            => '',
                                        'phone2'            => '',
                                    ]
                                ];
                            }
                        }

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* facility */
    /* spa booking tracking */
    public function spaBookingTracking(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $postData = [
                            'user_id'       => $checkUser->id,
                            'member_code'   => $checkUser->user_code,
                            'name'          => $checkUser->name,
                            'email'         => $checkUser->email,
                            'phone'         => $checkUser->phone_number_1
                        ];
                        SpaBookingTracking::insert($postData);

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Spa Booking Activity Submitted !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* spa booking tracking */
    /* day special */
    public function daySpecial(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['menu_date'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);

            $menu_date                    = $requestData['menu_date'];
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $currentDate = date('Y-m-d');
                        $getCookingDaySpecialMenus = CookingDaySpecial::select('image_name')->where('status', '=', 1)->where('menu_date', '>=', $currentDate)->get();
                        /* notification read & count */
                        // $notificationIds = Notification::select('id')->where('type', '=', 'dayspecial')->get();
                        // if ($notificationIds) {
                        //     foreach ($notificationIds as $notificationId) {
                        //         UserNotification::where('user_id', '=', $uId)->where('notification_id', '=', $notificationId->id)->update(['status' => 1]);
                        //     }
                        // }
                        /* notification read & count */
                        if ($getCookingDaySpecialMenus) {
                            foreach ($getCookingDaySpecialMenus as $getCookingDaySpecialMenu) {
                                $apiResponse[] = env('UPLOADS_URL') . $getCookingDaySpecialMenu->image_name;
                            }
                        }
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* day special */
    /* club updates */
    public function clubUpdates(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        // $this->isJSON(file_get_contents('php://input'));
        // $requestData        = $this->extract_json(file_get_contents('php://input'));
        // $requiredFields     = ['menu_date'];
        $headerData         = $request->header();
        // if (!$this->validateArray($requiredFields, $requestData)){
        //     $apiStatus          = FALSE;
        //     $apiMessage         = 'All Data Are Not Present !!!';
        // }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $currentDate        = date('Y-m-d');
                        $events             = Events::where('validity', '>=', $currentDate)->where('status', '=', 1)->orderBy('id', 'DESC')->get();
                        /* notification read & count */
                            // $notificationIds = Notification::select('id')->where('type', '=', 'event')->get();
                            // if ($notificationIds) {
                            //     foreach ($notificationIds as $notificationId) {
                            //         UserNotification::where('user_id', '=', $uId)->where('notification_id', '=', $notificationId->id)->update(['status' => 1]);
                            //     }
                            // }
                        /* notification read & count */
                        if ($events) {
                            foreach ($events as $event) {
                                $apiResponse[] = [
                                    'title'                 => $event->event_name,
                                    'details_1'             => $event->details_1,
                                    'details_2'             => $event->details_2,
                                    'day'                   => $event->day,
                                    'month'                 => $event->month,
                                    'event_image'           => env('UPLOADS_URL') . 'enentimg/' . $event->event_image,
                                    'event_image_2'         => env('UPLOADS_URL') . 'enentimg/' . $event->event_image_2,
                                    'posted_by'             => 'CCFC',
                                ];
                            }
                            // $notification_unread_count = UserNotification::where('user_id', '=', $uId)->where('status', '=', 0)->count();
                            // $apiResponse[]['notification_unread_count'] = $notification_unread_count;
                        }

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* club updates */
    /* must read */
    public function mustRead(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        // $this->isJSON(file_get_contents('php://input'));
        // $requestData        = $this->extract_json(file_get_contents('php://input'));
        // $requiredFields     = ['menu_date'];
        $headerData         = $request->header();
        // if (!$this->validateArray($requiredFields, $requestData)){
        //     $apiStatus          = FALSE;
        //     $apiMessage         = 'All Data Are Not Present !!!';
        // }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $circulars          = [];
                        $ruleRegulation     = [];
                        /* circulars */
                        $currentDate        = date('Y-m-d');
                        $notices            = circular::where('validity', '>=', $currentDate)->where('status', '=', 1)->orderBy('id', 'DESC')->get();
                        /* notification read & count */
                        // $notificationIds = Notification::select('id')->where('type', '=', 'circular')->get();
                        // if ($notificationIds) {
                        //     foreach ($notificationIds as $notificationId) {
                        //         UserNotification::where('user_id', '=', $uId)->where('notification_id', '=', $notificationId->id)->update(['status' => 1]);
                        //     }
                        // }
                        /* notification read & count */
                        if ($notices) {
                            foreach ($notices as $notice) {
                                $circulars[] = [
                                    'title'                 => $notice->details_1,
                                    'details_1'             => $notice->details_2,
                                    'day'                   => $notice->day,
                                    'month'                 => $notice->month,
                                    'circular_image'        => (($notice->circular_image != '') ? env('UPLOADS_URL') . 'circularimg/' . $notice->circular_image : env('UPLOADS_URL') . 'circularimg/' . $notice->circular_image2),
                                    'posted_by'             => 'CCFC',
                                ];
                            }
                        }
                        /* circulars */
                        /* rules & regulations */
                        $page_slug          = 'Rules regulation';
                        $staticPage         = DB::table('content_category_content_page')
                            ->select('content_categories.name as category_name', 'content_pages.title', 'content_pages.page_text')
                            ->join('content_categories', 'content_categories.id', '=', 'content_category_content_page.content_category_id')
                            ->join('content_pages', 'content_pages.id', '=', 'content_category_content_page.content_page_id')
                            ->where(['content_categories.slug' => $page_slug])
                            ->first();
                        if ($staticPage) {
                            $ruleRegulation    = [
                                'category_name' => $staticPage->category_name,
                                'title'         => $staticPage->title,
                                'page_text'     => $staticPage->page_text,
                            ];
                        }
                        /* rules & regulations */

                        $apiResponse        = [
                            'circulars'         => $circulars,
                            'ruleRegulation'    => $ruleRegulation,
                        ];
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* must read */
    /* billing */
    public function billing(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        // // $token = "N3bwPrgB4wzHytcBkrvd6duSAX46ksfh9zOGPGnzwL8YladUpD-XH0DD_ZVBfdktfuPvgMbHg4uvBNBzibf2qEvPWh-HlzMFwnWJCfI8uW7-RBbpBj5oPlL9KPj7jxL8kaHDB6Fvl1fc8KZfYpZlRKRRTXIqsOkWt4Wenzz8I-D42AQzY5u-4FF1lDN3pepkwSL6xxXEb6wHExSHYlqT_9mKOB-6P-h6uWeqLETbFnft0CBvzwo9rJ14Gvu1YesR_Yte88Xg9R1K4_2mlY93YxYJGI7I3LkPSsVBfPW1SkzmdWo3HRJci6nRl36U_Llc";

                        $url = "https://ccfcmemberdata.in/api/MemberMonthlyBalance/?MCODE=" . $checkUser->user_code . "&FromDate=01-apr-2020&ToDate=01-jun-2021";
                        $postData = ['MCODE' => $checkUser->user_code, 'FromDate' => '01-apr-2020', 'ToDate' => '01-jun-2021'];
                        $response = $this->makeCurlRequest($url, $postData);
                        $transactions = $this->getClubmanResponseData($response);


                        // $url = "https://ccfcmemberdata.in/api/MemberMonthlyBalance/?MCODE=" . $checkUser->user_code . "&FromDate=01-apr-2020&ToDate=01-jun-2021";
                        // $curl = curl_init($url);
                        // curl_setopt($curl, CURLOPT_URL, $url);
                        // curl_setopt($curl, CURLOPT_POST, true);
                        // curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                        // $headers = array(
                        //    "Authorization: Bearer 5tdpn6yeoycRKbWd0311m1B5S-ZKMfU2syAD50kiquOX20GbmXF89Z1-vvsN01WTAIRWHdRESd8nRWZJrC7xuHkClh63BPg1PCpZHKpDOjmtvgJL8ErYrup7PLG2LZHkbjDh6bFb54VyUsvZm4OzzIPI9QVKhTf2ui5Pmd8CzHJZUK-4Jd-aOmQFfhuertA5KuIRrNdHTzA7w1hEYHO9Hq9J_pkME7BhNpjWp44Z3R2YeLuQbskl_rMypzLj5icdoPWgCsxA1bU9iGo5x3heaP8lHliiSx3SeeYpBMe22DRaarXJYc5pxFJ1tuEKDoxn",
                        //    "Content-Type: application/json",
                        //    "Content-Length: 0",
                        // );
                        // curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
                        // //for debug only!
                        // curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
                        // curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);

                        // $resp = curl_exec($curl);
                        // $transactions = json_decode($resp, true)['data'];
                        // Helper::pr($transactions);

                        $monthly_billing                = [];
                        $daily_billing                  = [];
                        $user_outstanding_balance       = 0;
                        if ($transactions) {
                            $user_outstanding_balance   = $transactions[0]['Balance'];
                            foreach ($transactions as $transaction) {
                                /* summarized bill */
                                $summarized_bill_link = '';
                                if (
                                    SearchInvoicePdf::isBillUploaded(implode("_", explode(" ", $transaction['Month']))) &&
                                    !empty(SearchInvoicePdf::getSummaryBillLinkApp(
                                        $checkUser->user_code,
                                        $transaction['Month']
                                    ))
                                ) {
                                    $summarized_bill_link = SearchInvoicePdf::getSummaryBillLinkApp($checkUser->user_code,  $transaction['Month']);
                                }
                                /* summarized bill */
                                /* detailed bill */
                                $detailed_bill_link = '';
                                if (
                                    SearchInvoicePdf::isBillUploaded(implode("_", explode(
                                        " ",
                                        $transaction['Month']
                                    ))) &&
                                    !empty(SearchInvoicePdf::getDetailBillLinkApp(
                                        $checkUser->user_code,
                                        $transaction['Month']
                                    ))
                                ) {
                                    $detailed_bill_link = SearchInvoicePdf::getDetailBillLinkApp($checkUser->user_code,  $transaction['Month']);
                                }
                                /* detailed bill */
                                $bill_list = [];
                                $monthly_billing[] = [
                                    'month'                 => $transaction['Month'],
                                    'opening_balance'       => $transaction['LastBalance'],
                                    'total_receipts'        => $transaction['paidamount'],
                                    'total_invoice'         => $transaction['debitamount'],
                                    'closing_balance'       => $transaction['Balance'],
                                    'summarized_bill'       => $summarized_bill_link,
                                    'detailed_bill'         => $detailed_bill_link,
                                    // 'bill_list'             => $bill_list,
                                ];
                            }
                        }
                        $user                           = [
                            'name'                              => $checkUser->name,
                            'email'                             => $checkUser->email,
                            'phone'                             => $checkUser->phone_number_1,
                            'user_code'                         => $checkUser->user_code,
                            'user_outstanding_balance'          => $user_outstanding_balance,
                        ];

                        $apiResponse        = [
                            'user'              => $user,
                            'monthly_billing'   => $monthly_billing,
                            'daily_billing'     => $daily_billing,
                        ];
                        // Helper::pr($transactions);

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function billingList(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['billing_month_year'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token               = $headerData['authorization'][0];
            $getTokenValue                  = $this->tokenAuth($app_access_token);
            $billing_month_year             = $requestData['billing_month_year'];
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        // $token = "N3bwPrgB4wzHytcBkrvd6duSAX46ksfh9zOGPGnzwL8YladUpD-XH0DD_ZVBfdktfuPvgMbHg4uvBNBzibf2qEvPWh-HlzMFwnWJCfI8uW7-RBbpBj5oPlL9KPj7jxL8kaHDB6Fvl1fc8KZfYpZlRKRRTXIqsOkWt4Wenzz8I-D42AQzY5u-4FF1lDN3pepkwSL6xxXEb6wHExSHYlqT_9mKOB-6P-h6uWeqLETbFnft0CBvzwo9rJ14Gvu1YesR_Yte88Xg9R1K4_2mlY93YxYJGI7I3LkPSsVBfPW1SkzmdWo3HRJci6nRl36U_Llc";
                        /* bill list */
                        $bill_list  = [];
                        $Month      = str_replace(" ", "-", $billing_month_year);
                        $url        = "https://ccfcmemberdata.in/Api/MemberTransactionMonthly/POST?mcode=" . $checkUser->user_code . "&month=" . $Month . "";
                        $postData   = ['mcode' => $checkUser->user_code, 'month' => $Month];
                        $response   = $this->makeCurlRequest($url, $postData);

                        $bills      = $this->getClubmanResponseData($response);

                        // echo '<pre>';print_r($bills);die;
                        // $url = "https://ccfcmemberdata.in/Api/MemberTransactionMonthly/POST?mcode=" . $checkUser->user_code . "&month=" . $Month . "";
                        // $curl = curl_init($url);
                        // curl_setopt($curl, CURLOPT_URL, $url);
                        // curl_setopt($curl, CURLOPT_POST, true);
                        // curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                        // $headers = array(
                        //    "Authorization: Bearer 5tdpn6yeoycRKbWd0311m1B5S-ZKMfU2syAD50kiquOX20GbmXF89Z1-vvsN01WTAIRWHdRESd8nRWZJrC7xuHkClh63BPg1PCpZHKpDOjmtvgJL8ErYrup7PLG2LZHkbjDh6bFb54VyUsvZm4OzzIPI9QVKhTf2ui5Pmd8CzHJZUK-4Jd-aOmQFfhuertA5KuIRrNdHTzA7w1hEYHO9Hq9J_pkME7BhNpjWp44Z3R2YeLuQbskl_rMypzLj5icdoPWgCsxA1bU9iGo5x3heaP8lHliiSx3SeeYpBMe22DRaarXJYc5pxFJ1tuEKDoxn",
                        //    "Content-Type: application/json",
                        //    "Content-Length: 0",
                        // );
                        // curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
                        // //for debug only!
                        // curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
                        // curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);

                        // $resp = curl_exec($curl);
                        // $bills = json_decode($resp, true)['data'];

                        $key = array_column($bills, 'BILLDATE');
                        array_multisort($key, SORT_DESC, $bills);

                        if ($bills) {
                            foreach ($bills as $bill) {
                                $bill_list[] = [
                                    'BILLDETAILS'   => $bill['BILLDETAILS'],
                                    'AMOUNT'        => number_format($bill['AMOUNT'], 2),
                                    'BILLDATE'      => date_format(date_create($bill['BILLDATE']), "d-M-Y")
                                ];
                            }
                        }
                        /* bill list */

                        $apiResponse        = $bill_list;
                        // Helper::pr($transactions);

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function billingDetail(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['billdetails'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token               = $headerData['authorization'][0];
            $getTokenValue                  = $this->tokenAuth($app_access_token);
            $billdetails                    = $requestData['billdetails'];
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $generalSettings    = GeneralSetting::find(1);
                        $item_reporting_time_in_hrs = $generalSettings->item_reporting_time_in_hrs;
                        // $token = "5tdpn6yeoycRKbWd0311m1B5S-ZKMfU2syAD50kiquOX20GbmXF89Z1-vvsN01WTAIRWHdRESd8nRWZJrC7xuHkClh63BPg1PCpZHKpDOjmtvgJL8ErYrup7PLG2LZHkbjDh6bFb54VyUsvZm4OzzIPI9QVKhTf2ui5Pmd8CzHJZUK-4Jd-aOmQFfhuertA5KuIRrNdHTzA7w1hEYHO9Hq9J_pkME7BhNpjWp44Z3R2YeLuQbskl_rMypzLj5icdoPWgCsxA1bU9iGo5x3heaP8lHliiSx3SeeYpBMe22DRaarXJYc5pxFJ1tuEKDoxn";
                        /* bill details */
                        $bill_details   = [];
                        $url            = "https://ccfcmemberdata.in/Api/MemberTransDet/POST?mcode=" . $checkUser->user_code . "&billdetails=" . $billdetails . "";
                        $postData       = ['mcode' => $checkUser->user_code, 'billdetails' => $billdetails];
                        $response       = $this->makeCurlRequest($url, $postData);
                        // $bills          = json_decode($response, true)['data'];

                        $bills      = $this->getClubmanResponseData($response);

                        // $url = "https://ccfcmemberdata.in/Api/MemberTransDet/POST?mcode=" . $checkUser->user_code . "&billdetails=" . $billdetails . "";
                        // $curl = curl_init($url);
                        // curl_setopt($curl, CURLOPT_URL, $url);
                        // curl_setopt($curl, CURLOPT_POST, true);
                        // curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
                        // $headers = array(
                        //    "Authorization: Bearer 5tdpn6yeoycRKbWd0311m1B5S-ZKMfU2syAD50kiquOX20GbmXF89Z1-vvsN01WTAIRWHdRESd8nRWZJrC7xuHkClh63BPg1PCpZHKpDOjmtvgJL8ErYrup7PLG2LZHkbjDh6bFb54VyUsvZm4OzzIPI9QVKhTf2ui5Pmd8CzHJZUK-4Jd-aOmQFfhuertA5KuIRrNdHTzA7w1hEYHO9Hq9J_pkME7BhNpjWp44Z3R2YeLuQbskl_rMypzLj5icdoPWgCsxA1bU9iGo5x3heaP8lHliiSx3SeeYpBMe22DRaarXJYc5pxFJ1tuEKDoxn",
                        //    "Content-Type: application/json",
                        //    "Content-Length: 0",
                        // );
                        // curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
                        // //for debug only!
                        // curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
                        // curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);

                        // $resp = curl_exec($curl);
                        // // Helper::pr($resp);
                        // $bills = json_decode($resp, true)['data'];

                        if ($bills) {
                            foreach ($bills as $bill) {
                                $BILLDATE           = $bill['BILLDATE'];
                                $CURRENT_TIMESTAMP  = date('Y-m-d H:i:s');

                                // Create DateTime objects from the date and time strings
                                $date1 = new DateTime($BILLDATE);
                                $date2 = new DateTime($CURRENT_TIMESTAMP);

                                // Calculate the difference
                                $interval = $date1->diff($date2);

                                // Get the difference in hours
                                $hours = ($interval->days * 24) + $interval->h + ($interval->i / 60) + ($interval->s / 3600);
                                if ($hours <= 72) {
                                    $IS_REPORT = 1;
                                } else {
                                    $IS_REPORT = 0;
                                }


                                $bill_details[]     = [
                                    'BILLDETAILS'       => $bill['BILLDETAILS'],
                                    'BILLDATE'          => date_format(date_create($bill['BILLDATE']), "d-M-Y h:i:s a"),
                                    'ITEMDESC'          => $bill['ITEMDESC'],
                                    'QTY'               => $bill['QTY'],
                                    'RATE'              => number_format($bill['RATE'], 2),
                                    'AMOUNT'            => number_format($bill['AMOUNT'], 2),
                                    'TAXAMOUNT'         => number_format($bill['TAXAMOUNT'], 2),
                                    'BILLAMT'           => number_format($bill['BILLAMT'], 2),
                                    'IS_REPORT'         => $IS_REPORT
                                ];
                            }
                        }
                        /* bill details */

                        $apiResponse        = $bill_details;
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function billingReport(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['billdetails', 'itemdesc', 'comments', 'qty', 'bill_date'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }
        if ($headerData['key'][0] == $project_key) {
            $app_access_token               = $headerData['authorization'][0];
            $getTokenValue                  = $this->tokenAuth($app_access_token);
            $billdetails                    = $requestData['billdetails'];
            $itemdesc                       = $requestData['itemdesc'];
            $qty                            = $requestData['qty'];
            $comments                       = $requestData['comments'];
            $bill_date                      = $requestData['bill_date'];
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $postdata = [
                            'user_id'       => $uId,
                            'user_code'     => $checkUser->user_code,
                            'billdetails'   => $billdetails,
                            'itemdesc'      => $itemdesc,
                            'qty'           => $qty,
                            'comments'      => $comments,
                            'bill_date'     => $bill_date,
                        ];
                        BillReport::insert($postdata);

                        $mailData                   = [
                            'created_at'        => date('d-m-Y'),
                            'billdetails'       => $billdetails,
                            'itemdesc'          => $itemdesc,
                            'qty'               => $qty,
                            'comments'          => $comments,
                            'bill_date'         => $bill_date,
                            'name'              => $checkUser->name,
                            'email'             => $checkUser->email,
                            'user_code'         => $checkUser->user_code,
                        ];
                        /* send email */
                        $generalSettings    = GeneralSetting::find(1);
                        $subject            = $generalSettings->site_name . ' :: Bill Item Report';
                        $message            = view('email-templates.bill-details', $mailData);
                        // echo $message;die;
                        $this->sendMail($generalSettings->account_email, $subject, $message);
                        /* send email */

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Report Sucessfully Submitted Against ' . $billdetails . ' !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    public function makeCurlRequest($url, $postData = [])
    {
        $ch = curl_init();

        // Set cURL options
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 100); // Set a timeout
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        // If POST data is provided, make a POST request
        if (!empty($postData)) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
        }
        // $headers = array(
        //     "Authorization: Bearer 5tdpn6yeoycRKbWd0311m1B5S-ZKMfU2syAD50kiquOX20GbmXF89Z1-vvsN01WTAIRWHdRESd8nRWZJrC7xuHkClh63BPg1PCpZHKpDOjmtvgJL8ErYrup7PLG2LZHkbjDh6bFb54VyUsvZm4OzzIPI9QVKhTf2ui5Pmd8CzHJZUK-4Jd-aOmQFfhuertA5KuIRrNdHTzA7w1hEYHO9Hq9J_pkME7BhNpjWp44Z3R2YeLuQbskl_rMypzLj5icdoPWgCsxA1bU9iGo5x3heaP8lHliiSx3SeeYpBMe22DRaarXJYc5pxFJ1tuEKDoxn",
        //     "Content-Type: application/json",
        //     "Content-Length: 0",
        // );
        $headers = array(
            "Authorization: Bearer ZWfkQXe7s3UEv8sAndwtGVZWfPR7YDgN18v7t6rAw5AFRs67F1N2BlsusJR5HaOc9CRbFjy4e_WF80truA06siBF_8cqE44-chkiHaCEkXOlXeJYYbXiF3Zu_umiG94C5tzwuflBsrXnTAqAvlnG8RYfi2p_3qaLGycnTtxDiAXP9nRftIntfWe4A9H2GHkYi7U6ia4919nKjSdtx2vjNKwSnoJ4e11s6KEcIoDvMmTL1905hnGLFyDfJIe4nNE3wX4tT4VFmb8gYT8iU3nvxTmHZdcUDfbTg10kVAfcfrQ",
            "Content-Type: application/json",
            "Content-Length: 0",
        );
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        // Execute cURL request and get response
        $response = curl_exec($ch);

        if ($response === false) {
            Log::error('Clubman API cURL error', [
                'url' => $url,
                'error_no' => curl_errno($ch),
                'error' => curl_error($ch),
            ]);

            curl_close($ch);

            return '';
        }

        // Close cURL handle
        curl_close($ch);

        return $response;
    }
    private function getClubmanResponseData($response)
    {
        if (!is_string($response) || trim($response) === '') {
            return [];
        }

        $decodedResponse = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decodedResponse) || !array_key_exists('data', $decodedResponse)) {
            Log::warning('Invalid Clubman API response', [
                'json_error' => json_last_error_msg(),
                'response' => substr($response, 0, 500),
            ]);

            return [];
        }

        return is_array($decodedResponse['data']) ? $decodedResponse['data'] : [];
    }
    /* billing */
    /* make payment */
    public function makePayment(Request $request)
    {
        $request->validate(['amount' => ['required', 'numeric', 'min:1', 'max:10000000', 'regex:/^\d+(\.\d{1,2})?$/']]);
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['amount'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }

        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            $amount                     = $requestData['amount'];

            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        /******************* Insert into payment bill table  ********************/
                        $m_bill_data['membership_no']   = $checkUser->user_code;
                        $m_bill_data['amount']          = $amount;
                        $m_bill_data['submit_time']     = date("Y-m-d H:i:s");
                        $i_inserted_bill_id             = PaymentBill::insertGetId($m_bill_data);
                        /******************* Insert into payment bill table  ********************/

                        /******************* Insert into payment master with payment bill id table  ********************/
                        $m_send_data['membership_no']           = $checkUser->user_code;
                        $m_send_data['pg_name']                 = 'payu';
                        $m_send_data['vpc_MerchTxnRef']         = '';
                        $m_send_data['pay_type']                = 'bill';
                        $m_send_data['pay_type_id']             = @$i_inserted_bill_id;
                        $m_send_data['reason_code']             = '';
                        $m_send_data['amount']                  = $amount;
                        $m_send_data['payu_txnid']              = substr(hash('sha256', mt_rand() . microtime()), 0, 20);
                        $m_send_data['bill_trans_ref_no']       = '';
                        $m_send_data['decision']                = '';
                        $m_send_data['auth_code']               = '';
                        $m_send_data['message']                 = '';
                        $m_send_data['serialyze_field']         = '';
                        $m_send_data['submit_time']             = date("Y-m-d H:i:s");
                        $m_send_data['return_time']             = date("Y-m-d H:i:s");
                        $m_send_data['ip_address']              = $_SERVER['REMOTE_ADDR'];
                        $m_send_data['source']                  = 'mobile';
                        $m_send_data['booked_by']               = 'member';

                        $i_inserted_payment_id = PaymentDetail::insertGetId($m_send_data);
                        /******************* Insert into payment master with payment bill id table  ********************/

                        $apiResponse = [
                            'pay_type_id'       => $i_inserted_bill_id,
                            'payment_id'        => $i_inserted_payment_id,
                            'payment_amount'    => $amount,
                            'txnid'             => $m_send_data['payu_txnid'],
                            'name'              => $checkUser->name,
                            'email'             => $checkUser->email,
                            'phone'             => $checkUser->phone_number_1,
                            'payment_link'      => url('app-webview-payment/index.php?param=' . Helper::encoded($i_inserted_payment_id)),
                        ];

                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Payment Preview Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* make payment */
    /* payu reponse */
    public function paymentCredentials(Request $request)
    {
        $user = $this->mobilePaymentUser($request);
        $gateway = config('payu.gateways.' . config('payu.default'));
        $razorpayKey = config('services.razorpay.key');
        if (!$gateway || empty($gateway->key) || empty($razorpayKey)) {
            return response()->json(['status' => false, 'message' => 'Payment keys are not configured.', 'data' => []], 503);
        }

        return response()->json([
            'status' => true,
            'message' => 'Payment keys available.',
            'data' => [
                'razorpay' => ['key_id' => $razorpayKey],
                'payu' => ['key' => $gateway->key, 'mode' => $gateway->mode, 'enabled' => true],
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function paymentHash(Request $request)
    {
        $user = $this->mobilePaymentUser($request);
        $data = $request->validate([
            'hashName' => 'required|string|max:100',
            'hashString' => 'required|string|max:10000',
            'postSalt' => 'nullable|string|max:2000',
        ]);
        $gateway = config('payu.gateways.' . config('payu.default'));
        abort_unless($gateway && $gateway->key && $gateway->salt(), 503, 'PayU is not configured.');
        if ($data['hashName'] === 'quickPayEvent') {
            abort_unless(preg_match('/^(.*)\|([^|]+)\|$/s', $data['hashString'], $parts), 422, 'Invalid Quick Pay hash format.');
            $payload = json_decode($parts[1], true);
            abort_unless(is_array($payload) && !Validator::make($payload, [
                'amount' => 'required|numeric|gt:0|max:10000000',
                'requestId' => 'required|string|max:100',
                'requestType' => 'required|in:quickpay',
                'deviceId' => 'required|string|max:100',
                'userCredential' => 'required|string',
            ])->fails() && strtotime($parts[2]) !== false, 422, 'Invalid Quick Pay payload.');
            abort_unless($payload['userCredential'] === $gateway->key . ':' . $user->user_code,
                422, 'Invalid member credential.');
            // Hash the SDK string unchanged: its JSON bytes and timestamp are signed by PayU.
            return response()->json(['status' => true, 'data' => [
                $data['hashName'] => hash('sha512', $data['hashString'] . $gateway->salt() . ($data['postSalt'] ?? '')),
            ]])->header('Cache-Control', 'no-store');
        }
        if ($data['hashName'] === 'get_all_offer_details' && strpos($data['hashString'], '{') === 0) {
            abort_unless(preg_match('/^(.*)\|([^|]+)\|$/s', $data['hashString'], $parts), 422, 'Invalid offer hash format.');
            $payload = json_decode($parts[1], true);
            abort_unless(is_array($payload) && array_keys($payload) === ['amount'] &&
                !Validator::make($payload, ['amount' => 'required|numeric|gt:0|max:10000000'])->fails() &&
                strtotime($parts[2]) !== false, 422, 'Invalid offer hash payload.');
            // This SDK format contains no key; sign only the validated offer lookup with the configured merchant salt.
            return response()->json(['status' => true, 'data' => [
                $data['hashName'] => hash('sha512', $data['hashString'] . $gateway->salt() . ($data['postSalt'] ?? '')),
            ]])->header('Cache-Control', 'no-store');
        }
        if ($data['hashName'] === 'get_all_offer_details' && strpos($data['hashString'], '{') === 0) {
            abort_unless(preg_match('/^(.*)\|([^|]+)\|$/s', $data['hashString'], $parts), 422, 'Invalid offer hash format.');
            $payload = json_decode($parts[1], true);
            abort_unless(is_array($payload) && array_keys($payload) === ['amount'] &&
                !Validator::make($payload, ['amount' => 'required|numeric|gt:0|max:10000000'])->fails() &&
                strtotime($parts[2]) !== false, 422, 'Invalid offer hash payload.');
            // This SDK format contains no key; sign only the validated offer lookup with the configured merchant salt.
            return response()->json(['status' => true, 'data' => [
                $data['hashName'] => hash('sha512', $data['hashString'] . $gateway->salt() . ($data['postSalt'] ?? '')),
            ]])->header('Cache-Control', 'no-store');
        }
        abort_unless(strpos($data['hashString'], $gateway->key . '|') === 0, 422, 'Invalid merchant key.');
        $fields = explode('|', $data['hashString']);
        $sdkCommands = [
            'vas_for_mobile_sdk', 'payment_related_details_for_mobile_sdk', 'get_merchant_ibibo_codes',
            'get_checkout_details', 'get_sdk_configuration', 'get_all_offer_details',
            'eligibleBinsForEMI', 'getEmiAmountAccordingToInterest', 'check_offer_status', 'check_isDomestic',
            'get_user_cards', 'delete_user_card', 'edit_user_card', 'save_user_card',
            'get_payment_instrument', 'delete_payment_instrument', 'get_payment_details',
        ];
        $isSdkCommand = in_array($fields[1] ?? '', $sdkCommands, true);
        // SDK command payloads may contain pipes too; their length does not identify a payment hash.
        if ($data['hashName'] === 'payment_hash' || (!$isSdkCommand && count($fields) > 5)) {
            $attempt = PaymentDetail::where('payu_txnid', $fields[1] ?? '')
                ->where('membership_no', $user->user_code)->where('pg_name', 'payu')->first();
            abort_unless($attempt && is_numeric($fields[2] ?? null) &&
                round((float) $attempt->amount, 2) === round((float) $fields[2], 2) &&
                ($fields[3] ?? '') === $user->user_code && ($fields[6] ?? '') === $user->user_code,
                422, 'Invalid payment attempt.');
        } else {
            abort_unless($isSdkCommand, 422, 'Unsupported SDK hash command.');
            if (in_array($fields[1], ['get_user_cards', 'delete_user_card', 'edit_user_card', 'save_user_card', 'get_payment_instrument', 'delete_payment_instrument', 'get_payment_details', 'payment_related_details_for_mobile_sdk'], true)) {
                abort_unless(($fields[2] ?? '') === $gateway->key . ':' . $user->user_code ||
                    ($fields[1] === 'payment_related_details_for_mobile_sdk' && ($fields[2] ?? '') === 'default'),
                    422, 'Invalid member credential.');
            }
        }
        return response()->json(['status' => true, 'data' => [
            $data['hashName'] => hash('sha512', $data['hashString'] . $gateway->salt() . ($data['postSalt'] ?? '')),
        ]])->header('Cache-Control', 'no-store');
    }

    public function razorpayOrder(Request $request)
    {
        $user = $this->mobilePaymentUser($request);
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:1', 'max:10000000', 'regex:/^\d+(\.\d{1,2})?$/']]);
        $key = config('services.razorpay.key');
        $secret = config('services.razorpay.secret');
        abort_unless($key && $secret, 503, 'Razorpay is not configured.');
        try {
            $order = Http::withBasicAuth($key, $secret)->timeout(20)->post('https://api.razorpay.com/v1/orders', [
                'amount' => (int) round((float) $data['amount'] * 100),
                'currency' => 'INR',
                'receipt' => bin2hex(random_bytes(16)),
                'notes' => ['user_id' => $user->user_code, 'user_name' => $user->name],
            ])->throw()->json();
            return response()->json(['status' => true, 'data' => [
                'id' => $order['id'], 'amount' => $order['amount'], 'currency' => $order['currency'], 'key_id' => $key,
            ]]);
        } catch (\Throwable $exception) {
            Log::error('Mobile Razorpay order failed', ['user_id' => $user->id, 'error' => $exception->getMessage()]);
            return response()->json(['status' => false, 'message' => 'Payment could not be started.', 'data' => []], 502);
        }
    }

    private function mobilePaymentUser(Request $request): User
    {
        abort_unless($request->header('key') === 'facb6e0a6fcbe200dca2fb60dec75be7', 401);
        $token = $this->tokenAuth((string) $request->header('authorization', ''));
        abort_unless($token['status'], 401);
        $user = User::find($token['data'][1]);
        abort_unless($user && in_array($user->status, ['ACTIVE', 'INACTIVE'], true), 403);
        return $user;
    }

    public function payuResponse(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $responseCode = 200;
        $requestData        = $this->extract_json($request->getContent());
        if (!is_array($requestData)) {
            return response()->json(['status' => false, 'message' => 'Not JSON', 'data' => []], 422);
        }
        $sdkResponse = $requestData['payuResponse'] ?? null;
        if (is_string($sdkResponse)) {
            $sdkResponse = json_decode($sdkResponse, true);
        }
        if (is_array($sdkResponse) && isset($sdkResponse['result']) && is_array($sdkResponse['result'])) {
            $sdkResponse = $sdkResponse['result'];
        }
        if (is_array($sdkResponse)) {
            $requestData['payuResponse'] = $sdkResponse;
            $requestData += [
                'amount' => $sdkResponse['amount'] ?? null,
                'hash' => $sdkResponse['hash'] ?? null,
                'id' => $sdkResponse['txnid'] ?? null,
                'status' => $sdkResponse['status'] ?? null,
            ];
        }
        $requiredFields     = ['amount', 'hash', 'id', 'status', 'payuResponse'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            return response()->json(['status' => false, 'message' => 'All Data Are Not Present !!!', 'data' => []], 422);
        }

        if ($request->header('key') === $project_key) {
            $app_access_token           = (string) $request->header('authorization', '');
            $getTokenValue              = $this->tokenAuth($app_access_token);

            $amount                     = $requestData['amount'];
            $hash                       = $requestData['hash'];
            $txn_id                     = $requestData['id'];
            $status                     = $requestData['status'];
            $payuResponse               = $requestData['payuResponse'];
            $payuResponse               = is_array($payuResponse) ? $payuResponse : json_decode((string) $payuResponse, true);
            $paymentSucceeded           = in_array(strtolower((string) $status), ['success', 'successful'], true);
            if (!is_array($payuResponse) || !is_numeric($amount) || $amount <= 0 ||
                (!is_string($txn_id) && !is_int($txn_id)) || trim((string) $txn_id) === '') {
                return response()->json(['status' => false, 'message' => 'Invalid payment data.', 'data' => []], 422);
            }
            $verificationError = null;
            if (!$this->validMobilePayuResponse($payuResponse, $requestData, $verificationError)) {
                Log::warning('Mobile PayU verification rejected', ['reason' => $verificationError]);
                return response()->json([
                    'status' => false, 'message' => 'PayU response verification failed: ' . $verificationError,
                    'errors' => ['payuResponse' => [$verificationError]], 'data' => [],
                ], 422);
            }
            $txn_id = (string) $payuResponse['txnid'];
            $paymentSucceeded = $payuResponse['status'] === 'success';
            $clubmanPostingFailed = false;

            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $existingPayment = DB::table('payu_transactions')->where('transaction_id', $txn_id)->first();
                        if (!$existingPayment && (string) $requestData['id'] !== $txn_id) {
                            $existingPayment = DB::table('payu_transactions')->where('transaction_id', (string) $requestData['id'])->where('gateway', 'PayU')->first();
                            if ($existingPayment) {
                                $txn_id = $existingPayment->transaction_id;
                            }
                        }
                        if ($existingPayment && ((int) $existingPayment->paid_for_id !== (int) $uId || $existingPayment->paid_for_type !== User::class)) {
                            return response()->json(['status' => false, 'message' => 'Payment belongs to another member.', 'data' => []], 403);
                        }
                        if (!$existingPayment || $existingPayment->status !== 'successful') {
                            $postData = [
                                'paid_for_id'           => $uId,
                                'paid_for_type'         => 'App\Models\User',
                                'transaction_id'        => $txn_id,
                                'payment_source'        => 'mobile_app',
                                'gateway'               => 'PayU',
                                'body'                  => '',
                                'destination'           => 'https://ccfc1792.com/member/payment/status',
                                'hash'                  => $hash,
                                'response'              => json_encode($payuResponse),
                                'status'                => ($paymentSucceeded ? 'successful' : 'failed'),
                                'created_at'            => date('Y-m-d H:i:s'),
                                'updated_at'            => date('Y-m-d H:i:s'),
                            ];
                            // Helper::pr($postData);
                            // PayuTransaction::insert($postData);
                            if ($existingPayment) {
                                unset($postData['created_at']);
                            }
                            try {
                                DB::transaction(function () use ($txn_id, $uId, $postData) {
                                    $stored = DB::table('payu_transactions')->where('transaction_id', $txn_id)->lockForUpdate()->first();
                                    if ($stored && ((int) $stored->paid_for_id !== (int) $uId || $stored->paid_for_type !== User::class)) {
                                        throw new \RuntimeException('Payment belongs to another member.');
                                    }
                                    if (!$stored || $stored->status !== 'successful') {
                                        DB::table('payu_transactions')->updateOrInsert(['transaction_id' => $txn_id], $postData);
                                    }
                                });
                            } catch (\Throwable $exception) {
                                Log::error('Mobile PayU payment save failed', ['transaction_id' => $txn_id, 'error' => $exception->getMessage()]);
                                return response()->json(['status' => false, 'message' => 'Payment could not be saved. Contact support with your transaction ID.', 'data' => []], 500);
                            }
                        }
                        $payment = DB::table('payu_transactions')->where('transaction_id', $txn_id)->first();
                        $paymentSucceeded = $payment->status === 'successful';
                        if ($paymentSucceeded && $payment->clubman_status !== 'success') {
                            $payuResponse = json_decode($payment->response, true);
                            $amount = $payuResponse['amount'] ?? $amount;
                            $user = User::find($uId);
                            if (!empty($user) && $paymentSucceeded) {
                                // Mobile payments do not pass through the website's PayU status callback.
                                try {
                                    $postingError = DB::transaction(function () use ($txn_id, $user, $payuResponse, $amount) {
                                        $lockedPayment = DB::table('payu_transactions')->where('transaction_id', $txn_id)->lockForUpdate()->first();
                                        if ($lockedPayment->clubman_status === 'success') {
                                            return;
                                        }
                                        try {
                                            app(\App\Services\ClubmanPaymentPosting::class)->postAndRecord(
                                                (string) $txn_id,
                                                (string) $user->user_code,
                                                (string) (($payuResponse['mihpayid'] ?? '') ?: ($payuResponse['id'] ?? '')),
                                                (float) $amount,
                                                (string) (($payuResponse['mihpayid'] ?? '') ?: ($payuResponse['id'] ?? '')),
                                                'PayU payment against outstanding',
                                                'PayU'
                                            );
                                        } catch (\Throwable $exception) {
                                            // Commit the failure marker so an administrator can retry it.
                                            return $exception;
                                        }
                                    });
                                    if ($postingError instanceof \Throwable) {
                                        throw $postingError;
                                    }
                                } catch (\Throwable $exception) {
                                    $clubmanPostingFailed = true;
                                    Log::error('Clubman Payment Posting Failed (Mobile PayU)', [
                                        'transaction_id' => $txn_id,
                                        'error' => $exception->getMessage(),
                                    ]);
                                }

                                $emailInfo = array(
                                    'greeting' => "Dear, {$user->name}",
                                    'body'     => "Thank you for making payment of Rs." . $amount . ". Please note that payment is subject to realization and will reflect in your account in the next 24 working hours."
                                );
                                // Notification::send($user, new PayUEmailNotification($emailInfo));

                                $mailData                   = [
                                    'name'                  => $user->name,
                                    'transaction_id'        => $txn_id,
                                    'amount'                => $amount
                                ];
                                /* send email */
                                try {
                                    if (!$existingPayment || $existingPayment->status !== 'successful') {
                                        $generalSettings    = GeneralSetting::find(1);
                                        $subject            = $generalSettings->site_name . ' :: Payment Success';
                                        $message            = view('email-templates.payment-success', $mailData);
                                        $this->sendMail($checkUser->email, $subject, $message);
                                    }
                                } catch (\Throwable $exception) {
                                    Log::error('Mobile PayU receipt failed', ['transaction_id' => $txn_id, 'error' => $exception->getMessage()]);
                                }
                                /* send email */
                                /* insert notification */
                                // $fields = [
                                //     'type'          => 'payment',
                                //     'title'         => $generalSettings->site_name.' :: Payment Success',
                                //     'description'   => $generalSettings->site_name.' :: Payment Success Of Rs. ' . $amount,
                                // ];
                                // $notification_id = Notification::insertGetId($fields);
                                // $users = User::where('id', '=', $uId)->select('id')->orderBy('id', 'ASC')->get();
                                // if($users){
                                //     foreach($users as $user){
                                //         $fields2 = [
                                //             'user_id'                   => $user->id,
                                //             'notification_id'           => $notification_id
                                //         ];
                                //         UserNotification::insert($fields2);
                                //     }
                                // }
                                /* insert notification */
                                /* push notification */
                                // $title              = 'Payment has been completed successfully';
                                // $body               = "Thank you for making payment of Rs.".$amount.". Please note that payment is subject to realization and will reflect in your account in the next 24 working hours.";
                                // $type               = 'payment';
                                // $getUserFCMTokens   = UserDevice::select('fcm_token')->where('user_id', '=', $uId)->get();
                                // $tokens             = [];
                                // if($getUserFCMTokens){
                                //     foreach($getUserFCMTokens as $getUserFCMToken){
                                //         $response           = $this->sendCommonPushNotification($getUserFCMToken->fcm_token, $title, $body, $type);
                                //     }
                                // }
                                /* push notification */
                            }
                        }



                        $apiStatus          = TRUE;
                        $responseCode = 200;
                        if (!$paymentSucceeded) {
                            $apiMessage         = 'Payment Failed !!!';
                        } else {
                            $apiMessage         = $clubmanPostingFailed ? 'Payment saved. Clubman update is pending; please do not pay again.' : 'Payment Successfull !!!';
                        }
                        $apiResponse = ['transaction_id' => $txn_id, 'clubman_posting_failed' => $clubmanPostingFailed];

                        $apiExtraField      = 'response_code';
                        $apiExtraData       = $responseCode;
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                $responseCode = 401;
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode($responseCode);
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = $responseCode;
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        return response()->json(['status' => $apiStatus, 'message' => $apiMessage, 'data' => $apiResponse], $responseCode);
    }
    /* payu reponse */
    public function payuCancel(Request $request)
    {
        if ($request->header('key') !== 'facb6e0a6fcbe200dca2fb60dec75be7') {
            return response()->json(['status' => false, 'message' => 'Unauthenticate Request !!!', 'data' => []], 401);
        }
        $token = $this->tokenAuth((string) $request->header('authorization', ''));
        if (!$token['status']) {
            return response()->json(['status' => false, 'message' => (string) $token['data'], 'data' => []], 401);
        }
        $user = User::find($token['data'][1]);
        if (!$user || !in_array($user->status, ['ACTIVE', 'INACTIVE'], true)) {
            return response()->json(['status' => false, 'message' => 'Member account is unavailable.', 'data' => []], 403);
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return response()->json(['status' => false, 'message' => 'Not JSON', 'data' => []], 422);
        }
        $validator = Validator::make($data, [
            'id' => 'required|string|max:255',
            'status' => 'required|in:failed',
            'reason' => 'required|string|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => 'Invalid cancellation data.', 'errors' => $validator->errors(), 'data' => []], 422);
        }

        $result = DB::transaction(function () use ($data, $user) {
            $payment = DB::table('payu_transactions')->where('transaction_id', $data['id'])->lockForUpdate()->first();
            if ($payment) {
                abort_unless((int) $payment->paid_for_id === (int) $user->id && $payment->paid_for_type === User::class &&
                    $payment->gateway === 'PayU', 404);
                if ($payment->status === 'successful') {
                    return ['transaction_id' => $data['id'], 'payment_status' => 'successful'];
                }
            }
            $attempt = DB::table('payment_details')->where('payu_txnid', $data['id'])
                ->where('membership_no', $user->user_code)->where('pg_name', 'payu')
                ->where('source', 'mobile')->lockForUpdate()->first();
            abort_unless($payment || $attempt, 404, 'Payment attempt not found. Use the txnid returned by makepayment.');
            if ($attempt && ($attempt->status === 'success' || $attempt->decision === 'success')) {
                return ['transaction_id' => $data['id'], 'payment_status' => 'successful'];
            }
            $response = $payment ? (json_decode($payment->response, true) ?: []) : [];
            $body = $payment ? (json_decode($payment->body, true) ?: []) : [];
            // Cancellation does not have a signed gateway response; use only the stored amount.
            $amount = $attempt ? $attempt->amount : ($response['amount'] ?? $body['amount'] ?? null);
            abort_unless(is_numeric($amount) && $amount > 0, 422, 'Stored payment amount is missing.');
            $response['amount'] = $amount;
            $response['txnid'] = $data['id'];
            $response['status'] = 'failure';
            $response['comment'] = $data['reason'];
            $response['cancellation_reason'] = $data['reason'];
            $values = ['response' => json_encode($response), 'status' => 'failed', 'updated_at' => now()];
            if ($payment) {
                DB::table('payu_transactions')->where('id', $payment->id)->update($values);
            } else {
                DB::table('payu_transactions')->insert($values + [
                    'transaction_id' => $data['id'], 'paid_for_id' => $user->id, 'paid_for_type' => User::class,
                    'payment_source' => 'mobile_app', 'gateway' => 'PayU', 'body' => '',
                    'destination' => 'https://ccfc1792.com/member/payment/status', 'hash' => '', 'created_at' => now(),
                ]);
            }
            return ['transaction_id' => $data['id'], 'payment_status' => 'failed', 'amount' => $amount];
        });

        return response()->json([
            'status' => true,
            'message' => $result['payment_status'] === 'successful' ? 'Payment already completed. Cancellation ignored.' : 'Payment cancellation recorded.',
            'data' => $result,
        ]);
    }

    private function validMobilePayuResponse(array $response, array $data, ?string &$failureReason = null): bool
    {
        foreach (['key', 'txnid', 'amount', 'status', 'productinfo', 'firstname', 'email'] as $field) {
            if (!isset($response[$field]) || !is_scalar($response[$field])) {
                $failureReason = 'Missing or invalid field: ' . $field . '.';
                return false;
            }
        }
        $references = array_map('strval', array_filter([$response['txnid'], $response['mihpayid'] ?? null, $response['id'] ?? null], 'is_scalar'));
        if (!in_array((string) $data['id'], $references, true)) {
            $failureReason = 'Request ID does not match the PayU transaction or payment reference.';
            return false;
        }
        if (!is_numeric($response['amount']) || round((float) $response['amount'], 2) !== round((float) $data['amount'], 2)) {
            $failureReason = 'Request amount does not match the PayU amount.';
            return false;
        }
        if (!in_array($response['status'], ['success', 'failure', 'failed', 'pending'], true)) {
            $failureReason = 'Unsupported PayU status.';
            return false;
        }
        if ($response['status'] === 'success' && empty($response['mihpayid']) && empty($response['id'])) {
            $failureReason = 'Successful payment has no PayU payment reference.';
            return false;
        }
        foreach ($response as $value) {
            if (!is_scalar($value) && $value !== null) {
                $failureReason = 'PayU response contains a nested value.';
                return false;
            }
        }
        $gateway = collect(config('payu.gateways'))->first(function ($gateway) use ($response) {
            return $gateway->key === $response['key'];
        });
        if (!$gateway || !$gateway->salt()) {
            $failureReason = 'PayU merchant key is not configured or its salt is missing.';
            return false;
        }
        $fields = [$gateway->salt(), $response['status']];
        foreach (range(10, 1) as $index) {
            $fields[] = $response['udf' . $index] ?? '';
        }
        foreach (['email', 'firstname', 'productinfo', 'amount', 'txnid', 'key'] as $field) {
            $fields[] = $response[$field];
        }
        if (isset($response['additionalCharges'])) {
            array_unshift($fields, $response['additionalCharges']);
        }
        $hash = $response['hash'] ?? $data['hash'];
        if (!is_string($hash) || !hash_equals(hash('sha512', implode('|', $fields)), $hash)) {
            $failureReason = 'PayU hash mismatch. Check the server merchant salt and unchanged response fields.';
            return false;
        }
        return true;
    }

    /* razorpay response */
    public function razorpayResponse(Request $request)
    {
        $project_key = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus = true;
        $apiMessage = '';
        $apiResponse = [];
        $apiExtraField = '';
        $apiExtraData = '';        

        try {
            // ✅ Header auth check
            $headerData = $request->header();
            if (!isset($headerData['key'][0]) || $headerData['key'][0] !== $project_key) {
                $apiStatus = false;
                $apiMessage = 'Unauthenticated Request !!!';
                return $this->response_to_json($apiStatus, $apiMessage, []);
            }

            $app_access_token = $headerData['authorization'][0] ?? null;
            $getTokenValue = $this->tokenAuth($app_access_token);

            if (!$getTokenValue['status']) {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus = false;
                $apiMessage = $this->getResponseCode(http_response_code());
                $apiExtraField = 'response_code';
                $apiExtraData = http_response_code();
                return $this->response_to_json($apiStatus, $apiMessage, []);
            }

            $uId = $getTokenValue['data'][1];
            $checkUser = User::find($uId);
            if (!$checkUser || !in_array($checkUser->status, ['ACTIVE', 'INACTIVE'])) {
                $apiStatus = false;
                $apiMessage = 'Your Account Is Not Active Yet !!!';
                return $this->response_to_json($apiStatus, $apiMessage, []);
            }
            // Decode JSON input
            $json = $request->getContent();
            $this->isJSON($json);
            $requestData = $this->extract_json($json);

            // ✅ Extract 'data' block
            $data = $requestData['data'] ?? null;
            if(!isset($requestData['amount'])){
                $apiStatus = false;
                $apiMessage = 'Amount is Not Present !!!';
                return $this->response_to_json($apiStatus, $apiMessage, []);
            }
            $validator = Validator::make($requestData, [
                'amount' => 'required|numeric|gt:0',
                'status' => 'required|in:success,failed,failure,pending,created,authorized',
                'data' => 'nullable|array',
            ]);
            if ($validator->fails()) {
                return $this->response_to_json(false, 'Invalid payment amount or status.', []);
            }
            $amountInPaise = (int) round((float) $requestData['amount'] * 100);
            if ($requestData['status'] == 'success') {                
                if (!is_array($data) || Validator::make($data, [
                    'razorpay_payment_id' => 'required|string|max:100',
                    'razorpay_order_id' => 'required|string|max:100',
                    'razorpay_signature' => 'required|string|size:64',
                ])->fails()) {
                    $apiStatus = false;
                    $apiMessage = 'All Data Are Not Present !!!';
                    return $this->response_to_json($apiStatus, $apiMessage, []);
                }
            
                // ✅ Extract payment details
                $payment_id = $data['razorpay_payment_id'];
                $order_id = $data['razorpay_order_id'];
                $signature = $data['razorpay_signature'];

                // ✅ Fetch Razorpay Payment Details
                $api = new Api(
                    config('services.razorpay.key'),
                    config('services.razorpay.secret')
                );
                $api->utility->verifyPaymentSignature($data);
                $payment = $api->payment->fetch($payment_id);
                $order = $api->order->fetch($order_id);
                if ($payment->order_id !== $order_id || ($order->notes['user_id'] ?? null) !== $checkUser->user_code) {
                    return $this->response_to_json(false, 'Payment does not belong to this member or order.', []);
                }
                $amount = $payment->amount / 100;
                $status = $payment->status;

                // ✅ Verify Razorpay amount
                $get_amount = $requestData['amount'];
                if ($amountInPaise !== (int) $payment->amount) {
                    $apiStatus = false;
                    $apiMessage = 'Amount is not same!';
                    $apiResponse = [
                        'payment_amount' => $amount,
                        'get_amount' => $get_amount,
                    ];
                    return $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
                }

                // ✅ Prevent duplicate entry
                $checkTxn = DB::table('payu_transactions')->where('transaction_id', $payment_id)->count();
                if ($checkTxn > 0) {
                    $storedPayment = DB::table('payu_transactions')->where('transaction_id', $payment_id)->first();
                    $apiStatus = true;
                    $apiMessage = 'Transaction Already Exists.';
                    return $this->response_to_json($apiStatus, $apiMessage, ['payment_status' => $storedPayment->status]);
                }


                // ✅ Insert into DB
                $postData = [
                    'paid_for_id'       => $uId,
                    'paid_for_type'     => 'App\Models\User',
                    'transaction_id'    => $payment_id,
                    'payment_source'    => 'mobile_app',
                    'gateway'           => 'Razorpay',
                    'body'              => '',
                    'destination'       => 'https://ccfc1792.com/member/payment/razorpaycallback',
                    'hash'              => $signature,
                    'response'          => json_encode($payment->toArray()),
                    'status'            => $status === 'captured' ? 'successful' : ($status === 'failed' ? 'failed' : 'pending'),
                    'created_at'        => date('Y-m-d H:i:s'),
                    'updated_at'        => date('Y-m-d H:i:s'),
                ];

                DB::table('payu_transactions')->insert($postData);

                if ($status !== 'captured') {
                    return $this->response_to_json(true, $status === 'failed' ? 'Payment Failed !!!' : 'Payment Pending !!!', ['payment_status' => $status === 'failed' ? 'failed' : 'pending']);
                }

                $clubmanPostingFailed = $status === 'captured' && $this->postMobilePaymentToClubman(
                    $checkUser,
                    $payment_id,
                    (float) $amount,
                    'Razorpay'
                );
                $apiResponse['clubman_posting_failed'] = $clubmanPostingFailed;
                $apiResponse['payment_status'] = 'successful';

                // ✅ Send Email                
                $mailData = [
                    'name' => $checkUser->name,
                    'transaction_id' => $payment_id,
                    'amount' => $amount
                ];

                $generalSettings = GeneralSetting::find(1);
                $subject = $generalSettings->site_name . ' :: Razorpay Payment Success';
                $message = view('email-templates.payment-success', $mailData);

                $this->sendMail($checkUser->email, $subject, $message);                

                $apiStatus = true;
                $apiMessage = 'Payment Successful !!!';
                $apiExtraField = 'response_code';
                $apiExtraData = http_response_code(200);

                return $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
            } else {

                $paymentStatus = in_array($requestData['status'], ['failed', 'failure'], true) ? 'failed' : 'pending';
                $data = $data ?? [];
                // Razorpay amounts are stored in paise; the admin panel converts them to rupees.
                $data['amount'] = $amountInPaise;
                $data['status'] = $paymentStatus;
                // echo 'Razorpay Payment Failed: ' . json_encode($data);
                // ✅ Insert into DB
                $postData = [
                    'paid_for_id'       => $uId,
                    'paid_for_type'     => 'App\Models\User',
                    'transaction_id'    => $uId . '-' . $paymentStatus . '-' . bin2hex(random_bytes(8)),
                    'payment_source'    => 'mobile_app',
                    'gateway'           => 'Razorpay',
                    'body'              => '',
                    'destination'       => 'https://ccfc1792.com/member/payment/razorpaycallback',
                    'hash'              => '',
                    // 'response'          => json_encode($data->toArray()),
                    'response'          => json_encode($data),
                    'status'            => $paymentStatus,
                    'created_at'        => date('Y-m-d H:i:s'),
                    'updated_at'        => date('Y-m-d H:i:s'),
                ];
                // echo 'insert Data : ' . $postData;

                DB::table('payu_transactions')->insert($postData);

                // ✅ Send Email                
                // $mailData = [
                //     'name' => $checkUser->name,
                //     'transaction_id' => '',
                //     'amount' => $requestData['amount']
                // ];

                // $generalSettings = GeneralSetting::find(1);
                // $subject = $generalSettings->site_name . ' :: Razorpay Payment Failed';
                // $message = view('email-templates.payment-success', $mailData);

                // $this->sendMail($checkUser->email, $subject, $message);

                $apiStatus = true;
                $apiMessage = $paymentStatus === 'failed' ? 'Payment Failed !!!' : 'Payment Pending !!!';
                $apiExtraField = 'response_code';
                $apiExtraData = 200;

                return $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
                
            }
        } catch (SignatureVerificationError $e) {
            return response()->json(['status' => false, 'message' => 'Invalid payment signature.', 'data' => []], 422);
        } catch (\Exception $e) {
            Log::error('Razorpay Callback Error: ' . $e->getMessage());
            $apiStatus = false;
            $apiMessage = 'Server Error: ' . $e->getMessage();
            http_response_code(500);
            return $this->response_to_json($apiStatus, $apiMessage, []);
        }
    }

    /* razorpay response */
    /* notification */
    public function notification(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $notifications          = Notification::orderBy('id', 'DESC')->get();
                        if ($notifications) {
                            foreach ($notifications as $noti) {
                                $type           = $noti->type;
                                if ($type == 'circular') {
                                    $getCircular = circular::where('id', '=', $noti->ref_id)->first();
                                    $validity = (($getCircular) ? $getCircular->validity : '');
                                } elseif ($type == 'event') {
                                    $getEvent = Events::where('id', '=', $noti->ref_id)->first();
                                    $validity = (($getEvent) ? $getEvent->validity : '');
                                } elseif ($type == 'dayspecial') {
                                    $getCookingDaySpecial = CookingDaySpecial::where('id', '=', $noti->ref_id)->first();
                                    $validity = (($getCookingDaySpecial) ? $getCookingDaySpecial->menu_date : '');
                                } elseif ($type == 'outsideitem') {
                                    $getOutsideFood = OtherFoodItem::where('id', '=', $noti->ref_id)->first();
                                    $validity = (($getOutsideFood) ? $getOutsideFood->validity : '');
                                } else {
                                    $validity = $noti->created_at;
                                }
                                if ($validity != '') {
                                    if ($validity >= date('Y-m-d')) {
                                        $apiResponse[]  = [
                                            'title'                 => $noti->title,
                                            'description'           => $noti->description,
                                            'type'                  => $noti->type,
                                            // 'is_popup'              => $noti->is_popup,
                                            // 'popup_validity_date'   => $noti->popup_validity_date,
                                            // 'popup_validity_time'   => $noti->popup_validity_time,
                                            // 'popup_validity'        => $noti->popup_validity_date.' '.$noti->popup_validity_time,
                                            'created_at'            => Helper::time_ago($noti->created_at),
                                            'validity'              => $validity,
                                        ];
                                    }
                                }
                            }
                        }
                        /* read notification from user account */
                        UserNotification::where('user_id', '=', $uId)->update(['status' => 1]);
                        /* read notification from user account */
                        // $apiResponse        = [
                        //     'notification_unread_count' => 0
                        // ];
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* notification */
    /* profile update request */
    public function profileUpdateRequest(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['member', 'spouse', 'children1', 'children2', 'children3'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }

        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);

            $member                     = $requestData['member'];
            $spouse                     = $requestData['spouse'];
            $children1                  = $requestData['children1'];
            $children2                  = $requestData['children2'];
            $children3                  = $requestData['children3'];

            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        // Helper::pr($requestData);
                        $getUserDetails     = UserDetail::where('user_code_id', '=', $uId)->first();
                        if ($getUserDetails) {
                            $generalSetting = GeneralSetting::first();
                            if ($generalSetting->is_update_profile_request) {

                                $member_db_address          = $getUserDetails->address_1 . ' ' . $getUserDetails->address_2 . ' ' . $getUserDetails->address_3;

                                $member_dob                 = date_format(date_create($member['date_of_birth']), "Y-m-d");
                                $member_address             = $member['address'];
                                $member_city                = $member['city'];
                                $member_state               = $member['state'];
                                $member_pin                 = $member['pin'];
                                $member_dob_proof           = $member['dob_proof'];
                                $member_address_proof       = $member['address_proof'];
                                $member_is_dob_change       = $member['is_dob_change'];
                                $member_is_address_change   = $member['is_address_change'];

                                $spouse_dob                 = $spouse['dob'];
                                $spouse_dob_proof           = $spouse['dob_proof'];
                                $spouse_is_dob_change       = $spouse['is_dob_change'];

                                $member_dob_proof_file      = '';
                                $member_address_proof_file  = '';
                                $spouse_dob_proof_file      = '';
                                if (($member_is_dob_change == 1) && (empty($member_dob_proof))) {
                                    $apiStatus                              = FALSE;
                                    $apiMessage                             = 'Please Upload Member DOB Proof !!!';
                                } elseif (($member_is_address_change == 1) && (empty($member_address_proof))) {
                                    $apiStatus                              = FALSE;
                                    $apiMessage                             = 'Please Upload Member Address Proof !!!';
                                } elseif (($spouse_is_dob_change == 1) && (empty($spouse_dob_proof))) {
                                    $apiStatus                              = FALSE;
                                    $apiMessage                             = 'Please Upload Spouse DOB Proof !!!';
                                } else {
                                    if (($member_is_dob_change == 1) && (!empty($member_dob_proof))) {
                                        $proof_type             = $member['dob_proof']['type'];
                                        if (($proof_type != 'image/png') && ($proof_type != 'image/jpg') && ($proof_type != 'image/jpeg') && ($proof_type != 'image/gif')) {
                                            $extn = 'pdf';
                                        } else {
                                            if ($proof_type == 'image/png') {
                                                $extn = 'png';
                                            } elseif ($proof_type == 'image/jpg') {
                                                $extn = 'jpg';
                                            } elseif ($proof_type == 'image/jpeg') {
                                                $extn = 'jpeg';
                                            } elseif ($proof_type == 'image/gif') {
                                                $extn = 'gif';
                                            } else {
                                                $extn = 'png';
                                            }
                                        }
                                        $proof_file             = $member['dob_proof']['base64'];
                                        $image_array_1          = explode(";", $proof_file);
                                        $image_array_2          = explode(",", $image_array_1[0]);
                                        $data                   = base64_decode($image_array_2[0]);
                                        $member_dob_proof_file       = $checkUser->user_code . '-member-dob-' . time() . '.' . $extn;
                                        $file                   = public_path('/uploads/userimg/') . $member_dob_proof_file;
                                        file_put_contents($file, $data);
                                        // $fields['member_dob_proof']     = $member_dob_proof_file;
                                    }
                                    if (($member_is_address_change == 1) && (!empty($member_address_proof))) {
                                        $proof_type             = $member['address_proof']['type'];
                                        if (($proof_type != 'image/png') && ($proof_type != 'image/jpg') && ($proof_type != 'image/jpeg') && ($proof_type != 'image/gif')) {
                                            $extn = 'pdf';
                                        } else {
                                            if ($proof_type == 'image/png') {
                                                $extn = 'png';
                                            } elseif ($proof_type == 'image/jpg') {
                                                $extn = 'jpg';
                                            } elseif ($proof_type == 'image/jpeg') {
                                                $extn = 'jpeg';
                                            } elseif ($proof_type == 'image/gif') {
                                                $extn = 'gif';
                                            } else {
                                                $extn = 'png';
                                            }
                                        }
                                        $proof_file             = $member['address_proof']['base64'];
                                        $image_array_1          = explode(";", $proof_file);
                                        $image_array_2          = explode(",", $image_array_1[0]);
                                        $data                   = base64_decode($image_array_2[0]);
                                        $member_address_proof_file       = $checkUser->user_code . '-member-address-' . time() . '.' . $extn;
                                        $file                   = public_path('/uploads/userimg/') . $member_address_proof_file;
                                        file_put_contents($file, $data);
                                        // $fields['member_address_proof'] = '';
                                    }
                                    if (($spouse_is_dob_change == 1) && (!empty($spouse_dob_proof))) {
                                        $proof_type             = $spouse['dob_proof']['type'];
                                        if (($proof_type != 'image/png') && ($proof_type != 'image/jpg') && ($proof_type != 'image/jpeg') && ($proof_type != 'image/gif')) {
                                            $extn = 'pdf';
                                        } else {
                                            if ($proof_type == 'image/png') {
                                                $extn = 'png';
                                            } elseif ($proof_type == 'image/jpg') {
                                                $extn = 'jpg';
                                            } elseif ($proof_type == 'image/jpeg') {
                                                $extn = 'jpeg';
                                            } elseif ($proof_type == 'image/gif') {
                                                $extn = 'gif';
                                            } else {
                                                $extn = 'png';
                                            }
                                        }
                                        $proof_file             = $spouse['dob_proof']['base64'];
                                        $image_array_1          = explode(";", $proof_file);
                                        $image_array_2          = explode(",", $image_array_1[0]);
                                        $data                   = base64_decode($image_array_2[0]);
                                        $spouse_dob_proof_file       = $checkUser->user_code . '-spouse-dob-' . time() . '.' . $extn;
                                        $file                   = public_path('/uploads/userimg/') . $spouse_dob_proof_file;
                                        file_put_contents($file, $data);
                                        // $fields['spouse_dob_proof']     = '';
                                    }

                                    $fields = [
                                        'member_id'         => $uId,
                                        'member_code'       => $checkUser->user_code,
                                        'member_name'       => $member['name'],
                                        'member_email'      => (($checkUser->email != $member['email']) ? $member['email'] : ''),
                                        'member_phone1'     => (($getUserDetails->phone_1 != $member['phone_1']) ? $member['phone_1'] : ''),
                                        'member_phone2'     => (($getUserDetails->phone_2 != $member['phone_2']) ? $member['phone_2'] : ''),
                                        'member_phone3'     => (($getUserDetails->mobile_no != $member['phone_3']) ? $member['phone_3'] : ''),
                                        'member_dob'        => (($getUserDetails->date_of_birth != $member['date_of_birth']) ? $member['date_of_birth'] : ''),
                                        'member_since'      => (($getUserDetails->member_since != $member['member_since']) ? $member['member_since'] : ''),
                                        'member_sex'        => (($getUserDetails->sex != $member['sex']) ? $member['sex'] : ''),
                                        'member_address'    => (($member_db_address != $member['address']) ? $member['address'] : ''),
                                        'member_city'       => (($getUserDetails->city != $member['city']) ? $member['city'] : ''),
                                        'member_state'      => (($getUserDetails->state != $member['state']) ? $member['state'] : ''),
                                        'member_pin'        => (($getUserDetails->pin != $member['pin']) ? $member['pin'] : ''),
                                        'member_dob_proof'        => $member_dob_proof_file,
                                        'member_address_proof'    => $member_address_proof_file,
                                        'spouse_name'       => (($getUserDetails->spouse_name != $spouse['name']) ? $spouse['name'] : ''),
                                        'spouse_email'      => (($getUserDetails->spouse_email != $spouse['email']) ? $spouse['email'] : ''),
                                        'spouse_phone1'     => (($getUserDetails->spouse_phone_1 != $spouse['phone_1']) ? $spouse['phone_1'] : ''),
                                        'spouse_phone2'     => (($getUserDetails->spouse_phone_2 != $spouse['phone_2']) ? $spouse['phone_2'] : ''),
                                        'spouse_phone3'     => (($getUserDetails->spouse_mobile_no != $spouse['phone_3']) ? $spouse['phone_3'] : ''),
                                        'spouse_dob'        => (($getUserDetails->spouse_dob != $spouse['dob']) ? $spouse['dob'] : ''),
                                        'spouse_sex'        => (($getUserDetails->spouse_sex != $spouse['sex']) ? $spouse['sex'] : ''),
                                        'spouse_profession' => (($getUserDetails->spouse_business_profession != $spouse['profession']) ? $spouse['profession'] : ''),
                                        'spouse_dob_proof'  => $spouse_dob_proof_file,
                                        'children1_name'    => (($getUserDetails->children1_name != $children1['name']) ? $children1['name'] : ''),
                                        'children1_phone1'  => (($getUserDetails->children1_phone1 != $children1['phone_1']) ? $children1['phone_1'] : ''),
                                        'children1_dob'     => (($getUserDetails->children1_dob != $children1['dob']) ? $children1['dob'] : ''),
                                        'children1_sex'     => (($getUserDetails->children1_sex != $children1['sex']) ? $children1['sex'] : ''),
                                        'children2_name'    => (($getUserDetails->children2_name != $children2['name']) ? $children2['name'] : ''),
                                        'children2_phone1'  => (($getUserDetails->children2_phone1 != $children2['phone_1']) ? $children2['phone_1'] : ''),
                                        'children2_dob'     => (($getUserDetails->children2_dob != $children2['dob']) ? $children2['dob'] : ''),
                                        'children2_sex'     => (($getUserDetails->children2_sex != $children2['sex']) ? $children2['sex'] : ''),
                                        'children3_name'    => (($getUserDetails->children3_name != $children3['name']) ? $children3['name'] : ''),
                                        'children3_phone1'  => (($getUserDetails->children3_phone1 != $children3['phone_1']) ? $children3['phone_1'] : ''),
                                        'children3_dob'     => (($getUserDetails->children3_dob != $children3['dob']) ? $children3['dob'] : ''),
                                        'children3_sex'     => (($getUserDetails->children3_sex != $children3['sex']) ? $children3['sex'] : ''),
                                    ];

                                    // Helper::pr($fields);
                                    /* send email */
                                    $memberName         = $member['name'];
                                    $memberCode         = $checkUser->user_code;
                                    $generalSettings    = GeneralSetting::find(1);
                                    $senderEmail        = $generalSettings->account_email;
                                    $subject            = $generalSettings->site_name . ' :: Profile Update Request From ' . $memberName . ' (' . $memberCode . ') On ' . date("M d, Y h:i A");
                                    $message            = view('email-templates.profile-update-request', $fields);
                                    // echo $message;die;
                                    $this->sendMail($senderEmail, $subject, $message);
                                    /* send email */
                                    MemberProfileUpdateRequest::insert($fields);

                                    $apiStatus          = TRUE;
                                    http_response_code(200);
                                    $apiMessage         = 'Profile Update Request Successfully Submitted !!!';
                                    $apiExtraField      = 'response_code';
                                    $apiExtraData       = http_response_code();
                                }
                            } else {
                                $apiStatus                              = FALSE;
                                $apiMessage                             = 'Profile Update Request Is Currently Not Available !!!';
                            }
                        } else {
                            $apiStatus                              = FALSE;
                            $apiMessage                             = 'User Details Not Available !!!';
                        }
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* profile update request */
    /* get unread notification count */
    public function getUnreadNotificationCount(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $headerData         = $request->header();
        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        $unreadNotificationCount = 0;
                        $notification_unreads = UserNotification::where('user_id', '=', $uId)->where('status', '=', 0)->get();
                        if ($notification_unreads) {
                            foreach ($notification_unreads as $notification_unread) {
                                $noti          = Notification::where('id', '=', $notification_unread->notification_id)->first();
                                if ($noti) {
                                    $type           = $noti->type;
                                    if ($type == 'circular') {
                                        $getCircular = circular::where('id', '=', $noti->ref_id)->first();
                                        $validity = (($getCircular) ? $getCircular->validity : '');
                                    } elseif ($type == 'event') {
                                        $getEvent = Events::where('id', '=', $noti->ref_id)->first();
                                        $validity = (($getEvent) ? $getEvent->validity : '');
                                    } elseif ($type == 'dayspecial') {
                                        $getCookingDaySpecial = CookingDaySpecial::where('id', '=', $noti->ref_id)->first();
                                        $validity = (($getCookingDaySpecial) ? $getCookingDaySpecial->menu_date : '');
                                    } elseif ($type == 'outsideitem') {
                                        $getOutsideFood = OtherFoodItem::where('id', '=', $noti->ref_id)->first();
                                        $validity = (($getOutsideFood) ? $getOutsideFood->validity : '');
                                    } else {
                                        $validity = $noti->created_at;
                                    }
                                    if ($validity != '') {
                                        if ($validity >= date('Y-m-d')) {
                                            $unreadNotificationCount++;
                                        }
                                    }
                                }
                            }
                        }
                        // $notification_unread_count = UserNotification::where('user_id', '=', $uId)->where('status', '=', 0)->count();
                        $apiResponse        = [
                            'notification_unread_count' => $unreadNotificationCount
                        ];
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Data Available !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* get unread notification count */
    /* after login */
    /* test push notification */
    public function testPush(Request $request)
    {
        $project_key        = 'facb6e0a6fcbe200dca2fb60dec75be7';
        $apiStatus          = TRUE;
        $apiMessage         = '';
        $apiResponse        = [];
        $apiExtraField      = '';
        $apiExtraData       = '';
        $this->isJSON(file_get_contents('php://input'));
        $requestData        = $this->extract_json(file_get_contents('php://input'));
        $requiredFields     = ['title', 'body', 'type', 'image_link', 'fcm_token'];
        $headerData         = $request->header();
        if (!$this->validateArray($requiredFields, $requestData)) {
            $apiStatus          = FALSE;
            $apiMessage         = 'All Data Are Not Present !!!';
        }

        if ($headerData['key'][0] == $project_key) {
            $app_access_token           = $headerData['authorization'][0];
            $getTokenValue              = $this->tokenAuth($app_access_token);
            $title                      = $requestData['title'];
            $body                       = $requestData['body'];
            $type                       = $requestData['type'];
            $image_link                 = $requestData['image_link'];
            $fcm_token                  = $requestData['fcm_token'];

            if ($getTokenValue['status']) {
                $uId                        = $getTokenValue['data'][1];
                $expiry                     = date('d/m/Y H:i:s', $getTokenValue['data'][4]);
                $checkUser                  = User::where('id', '=', $uId)->first();
                if ($checkUser) {
                    if ($checkUser->status == 'ACTIVE' || $checkUser->status == 'INACTIVE') {
                        /* push notification */
                        $getUserFCMTokens   = UserDevice::select('fcm_token')->where('fcm_token', '=', $fcm_token)->get();
                        $tokens             = [];
                        if ($getUserFCMTokens) {
                            foreach ($getUserFCMTokens as $getUserFCMToken) {
                                $response = $this->sendCommonPushNotification($getUserFCMToken->fcm_token, $title, $body, $type, $image_link);
                            }
                        }
                        /* push notification */
                        $apiStatus          = TRUE;
                        http_response_code(200);
                        $apiMessage         = 'Notification Send Successfully !!!';
                        $apiExtraField      = 'response_code';
                        $apiExtraData       = http_response_code();
                    } else {
                        $apiStatus                              = FALSE;
                        $apiMessage                             = 'You Account Is Not Active Yet !!!';
                    }
                } else {
                    $apiStatus                              = FALSE;
                    $apiMessage                             = 'We Don\'t Recognize You !!!';
                }
            } else {
                http_response_code($getTokenValue['data'][2]);
                $apiStatus                      = FALSE;
                $apiMessage                     = $this->getResponseCode(http_response_code());
                $apiExtraField                  = 'response_code';
                $apiExtraData                   = http_response_code();
            }
        } else {
            $apiStatus          = FALSE;
            $apiMessage         = 'Unauthenticate Request !!!';
        }
        $this->response_to_json($apiStatus, $apiMessage, $apiResponse);
    }
    /* test push notification */
    /* test clubman api */
    public function testClubmanApi(Request $request)
    {
        $url = "https://ccfcmemberdata.in/Api/CardInfo/POST?mcode=G168";

        $curl = curl_init($url);
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);

        $headers = array(
            "Authorization: Bearer 5tdpn6yeoycRKbWd0311m1B5S-ZKMfU2syAD50kiquOX20GbmXF89Z1-vvsN01WTAIRWHdRESd8nRWZJrC7xuHkClh63BPg1PCpZHKpDOjmtvgJL8ErYrup7PLG2LZHkbjDh6bFb54VyUsvZm4OzzIPI9QVKhTf2ui5Pmd8CzHJZUK-4Jd-aOmQFfhuertA5KuIRrNdHTzA7w1hEYHO9Hq9J_pkME7BhNpjWp44Z3R2YeLuQbskl_rMypzLj5icdoPWgCsxA1bU9iGo5x3heaP8lHliiSx3SeeYpBMe22DRaarXJYc5pxFJ1tuEKDoxn",
            "Content-Type: application/json",
            "Content-Length: 0",
        );
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        //for debug only!
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);

        $resp = curl_exec($curl);
        curl_close($curl);
        Helper::pr($resp);
    }
    /* test clubman api */
    /*
    Get http response code
    Author : Subhomoy
    */
    private function getResponseCode($code = NULL)
    {
        if ($code !== NULL) {
            switch ($code) {
                case 100:
                    $text = 'Continue';
                    break;
                case 101:
                    $text = 'Switching Protocols';
                    break;
                case 200:
                    $text = 'OK';
                    break;
                case 201:
                    $text = 'Created';
                    break;
                case 202:
                    $text = 'Accepted';
                    break;
                case 203:
                    $text = 'Non-Authoritative Information';
                    break;
                case 204:
                    $text = 'No Content';
                    break;
                case 205:
                    $text = 'Reset Content';
                    break;
                case 206:
                    $text = 'Partial Content';
                    break;
                case 300:
                    $text = 'Multiple Choices';
                    break;
                case 301:
                    $text = 'Moved Permanently';
                    break;
                case 302:
                    $text = 'Moved Temporarily';
                    break;
                case 303:
                    $text = 'See Other';
                    break;
                case 304:
                    $text = 'Not Modified';
                    break;
                case 305:
                    $text = 'Use Proxy';
                    break;
                case 400:
                    $text = 'Unauthenticated Request !!!';
                    break;
                case 401:
                    $text = 'Token Not Found !!!';
                    break;
                case 402:
                    $text = 'Payment Required';
                    break;
                case 403:
                    $text = 'Token Has Expired !!!';
                    break;
                case 404:
                    $text = 'User Not Found !!!';
                    break;
                case 405:
                    $text = 'Method Not Allowed';
                    break;
                case 406:
                    $text = 'All Data Are Not Present !!!';
                    break;
                case 407:
                    $text = 'Proxy Authentication Required';
                    break;
                case 408:
                    $text = 'Request Time-out';
                    break;
                case 409:
                    $text = 'Conflict';
                    break;
                case 410:
                    $text = 'Gone';
                    break;
                case 411:
                    $text = 'Length Required';
                    break;
                case 412:
                    $text = 'Precondition Failed';
                    break;
                case 413:
                    $text = 'Request Entity Too Large';
                    break;
                case 414:
                    $text = 'Request-URI Too Large';
                    break;
                case 415:
                    $text = 'Unsupported Media Type';
                    break;
                case 500:
                    $text = 'Internal Server Error';
                    break;
                case 501:
                    $text = 'Not Implemented';
                    break;
                case 502:
                    $text = 'Bad Gateway';
                    break;
                case 503:
                    $text = 'Service Unavailable';
                    break;
                case 504:
                    $text = 'Gateway Time-out';
                    break;
                case 505:
                    $text = 'HTTP Version not supported';
                    break;
                default:
                    exit('Unknown http status code "' . htmlentities($code) . '"');
                    break;
            }
            $protocol = (isset($_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.0');
            header($protocol . ' ' . $code . ' ' . $text);
            $GLOBALS['http_response_code'] = $code;
        } else {
            $code = (isset($GLOBALS['http_response_code']) ? $GLOBALS['http_response_code'] : 200);
            $text = '';
        }
        return $text;
    }
    /*
    Generate JWT tokens for authentication
    Author : Subhomoy
    */
    private static function generateToken($userId, $email, $phone)
    {
        $token      = array(
            'id'                => $userId,
            'email'             => $email,
            'phone'             => $phone,
            'exp'               => time() + (30 * 24 * 60 * 60) // 30 days
        );
        // pr($token);
        return JWT::encode($token, TOKEN_SECRET, 'HS256');
    }
    /*
    Check Authentication
    Author : Subhomoy
    */
    private function tokenAuth($appAccessToken)
    {
        if (isset($appAccessToken) && !empty($appAccessToken)) :
            $userdata = $this->matchToken($appAccessToken);
            // pr($userdata);
            if ($userdata['status']) :
                $checkToken =  UserDevice::where('user_id', '=', $userdata['data']->id)->where('app_access_token', '=', $appAccessToken)->first();
                // echo $this->db->last_query();
                // pr($userdata);
                if (!empty($checkToken)) :
                    if ($userdata['data']->exp && $userdata['data']->exp > time()) :
                        $tokenStatus = array(TRUE, $userdata['data']->id, $userdata['data']->email, $userdata['data']->phone, $userdata['data']->exp);
                    else :
                        $tokenStatus = array(FALSE, 'Token Has Expired 1 !!!');
                    endif;
                else :
                    $tokenStatus = array(FALSE, 'Token Has Expired 2 !!!');
                endif;
            else :
                $tokenStatus = array(FALSE, 'Token Not Found !!!');
            endif;
        else :
            $tokenStatus = array(FALSE, 'Token Not Found In Request !!!');
        endif;
        if ($tokenStatus[0]) :
            $this->userId           = $tokenStatus[1];
            $this->userEmail        = $tokenStatus[2];
            $this->userMobile       = $tokenStatus[3];
            $this->userExpiry       = $tokenStatus[4];
            // pr($tokenStatus);
            return array('status' => TRUE, 'data' => $tokenStatus);
        else :
            return array('status' => FALSE, 'data' => $tokenStatus[1]);
        // $this->response_to_json(FALSE, $tokenStatus[1]);
        endif;
    }
    /*
    Match JWT token with user token saved in database
    Author : Subhomoy
    */
    private static function matchToken($token)
    {
        // try{
        //     // $decoded    = JWT::decode($token, TOKEN_SECRET, 'HS256');
        //     $decoded    = JWT::decode($token, new Key(TOKEN_SECRET, 'HS256'));
        //     // pr($decoded);
        // } catch (\Exception $e) {
        //     //echo 'Caught exception: ',  $e->getMessage(), "\n";
        //     return array('status' => FALSE, 'data' => '');
        // }

        // return array('status' => TRUE, 'data' => $decoded);


        try {
            $key = "1234567890qwertyuiopmnbvcxzasdfghjkl";
            $decoded = JWT::decode($token, $key, array('HS256'));
            // $decodedData = (array) $decoded;
        } catch (\Throwable $e) {
            //echo 'Caught exception: ',  $e->getMessage(), "\n";
            return array('status' => FALSE, 'data' => '');
        }
        return array('status' => TRUE, 'data' => $decoded);
    }
}
