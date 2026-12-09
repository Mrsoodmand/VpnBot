<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Lib\Jdf;
use App\Lib\PasarGuard;
use App\Models\Carts;
use App\Models\Countries;
use App\Models\ExtraBandwidth;
use App\Models\Inbounds;
use App\Models\Message;
use App\Models\Orders;
use App\Models\Panels;
use App\Models\Payment;
use App\Models\Plans;
use App\Models\PreOrder;
use App\Models\Seller;
use App\Models\SellerInbound;
use App\Models\Service;
use App\Models\Setting;
use App\Models\TelegramData;
use App\Models\User;
use App\Services\OrderCountryResolver;
use App\Services\BotKeyboardLayout;
use App\Services\OrderPricingService;
use App\Services\OrderLifecycleService;
use App\Services\PasarGuardPaymentService;
use App\Services\PaymentReceiptFormatter;
use App\Services\Telegram;
use App\Services\WpSyncService;
use App\Services\CustomerLoyaltyService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class TelegramBotController extends Controller
{
    use Concerns\BotPurchaseFlow;
    use Concerns\ManagesBotCatalog;
    use Concerns\ManagesBotSettings;
    use Concerns\LegacyBotAdminNavigation;
    use Concerns\ManagesOrderCountry;
    protected $chatId;
    protected $panel;
    protected $messageId;
    protected $method;

    protected $token;
    protected $telData;
    protected $text;
    protected $type;
    protected $user;
    protected $callbackData;
    protected $callbackId;
    protected $telegramSdk;
    protected $actorId;
    protected $isSeller;
    protected $isAdmin;
    protected $from;
    protected $isJoined = false;
    protected $isPhoto = false;
    protected $fileId = false;
    protected $file_unique_id;
    protected $customData = [];


    public function __construct(Request $request)
    {
        $data = $request->all();

        // Telegram also delivers channel/inline/reaction updates. These do not
        // belong to this bot's purchase flow and must be acknowledged without
        // creating an account with a missing Telegram identity.
        $event = $data['message'] ?? $data['callback_query']['message'] ?? $data['my_chat_member'] ?? null;
        if (!is_array($event) || !isset($event['chat']['id'])) {
            return;
        }

        $telData = new TelegramData();
        $telData->data = json_encode(['update_id'=>$data['update_id']??null,'kind'=>isset($data['callback_query'])?'callback_query':'message']);
        $telData->path = 'before';
        $telData->save();

        $this->token = env('TELEGRAM_BOT_TOKEN');
        $this->telegramSdk = new Telegram($this->token);

        if (array_key_exists('message', $data)) {

            $this->messageId = $data['message']['message_id'];
            $this->chatId = $data['message']['chat']['id'];
            $this->actorId = $data['message']['from']['id'] ?? $this->chatId;
            $this->type = 'text';
            if (!empty($data['message']['photo'])) {
                $this->text = "photo";
                $photo = end($data['message']['photo']);
                $this->fileId = $photo['file_id'];
                $this->file_unique_id = $photo['file_unique_id'] ?? null;
            } elseif (array_key_exists('text', $data['message'])) {
                $this->text = PersianNumToEn($data['message']['text']);
            }

        } elseif (array_key_exists('callback_query', $data)) {

            $this->chatId = $data['callback_query']['message']['chat']['id'];
            $this->messageId = $data['callback_query']['message']['message_id'];
            $this->callbackData = $data['callback_query']['data'];
            $this->callbackId = $data['callback_query']['id'];
            $this->type = 'callback_query';
            $this->from = $data['callback_query']['from'];
            $this->actorId = $data['callback_query']['from']['id'] ?? $this->chatId;

            if (array_key_exists('photo', $data['callback_query']['message'])) {
                $this->text = $data['callback_query']['message']['caption'];
                $this->isPhoto = true;
            } elseif (array_key_exists('text', $data['callback_query']['message'])) {
                $this->text = PersianNumToEn($data['callback_query']['message']['text']);
            }
        } elseif (array_key_exists('my_chat_member', $data)) {
            $this->chatId = $data['my_chat_member']['chat']['id'];
            $this->customData = [
                'oldStatus' => $data['my_chat_member']['old_chat_member']['status'],
                'newStatus' => $data['my_chat_member']['new_chat_member']['status'],
                $this->type = 'my_chat_member'
            ];
        }

        $this->telData = $data;


        $this->checkUser();
        $user = $this->user;
        $this->isSeller = (int) $user->is_seller === 1;
        $this->isAdmin = (int) $user->is_admin === 1;
        if ($user->path === 'adminCatalogSave' && ($user->tel_detail['catalog_edit']['k'] ?? '') === 'password') {
            $this->text = $data['message']['text'] ?? $this->text;
        }
    }

    public function index()
    {
        $user = $this->user;
        if (!$user) return response()->json(['ok' => true]);
        if ($this->type === 'my_chat_member') return $this->checkChatMember();
        if ($user->path == 'disabled') {
            return $this->botIsNotActive();
        }

        if ($user->status != 1) {
            return $this->accountIsDisabled();
        }

        if ($this->type === 'callback_query') {
            $this->method = 'edit';
            return $this->callbackQueryAction();
        }

        if ($this->chatId > 0) {
            switch ($this->type) {
                case "text":
                    $this->method = 'send';
                    return $this->NormalTextAction();
                    break;
                case "my_chat_member":
                    return $this->checkChatMember();
                    break;
            }
        }
    }

    protected function callbackQueryAction()
    {
//        try {
        $data = explode('|', $this->callbackData);

        if ($this->callbackData == 'ignore') {
            return $this->ignore();
        }
        $type = [];
        foreach ($data as $item) {
            $pair = explode('=', $item, 2);
            if (count($pair) !== 2 || $pair[0] === '') continue;
            $type[$pair[0]] = $pair[1];
        }
        if (empty($type['type'])) return $this->ignore();
        if (in_array($type['type'], ['CSP', 'CSC', 'CLN'], true)) {
            foreach (['s' => 's_id', 'c' => 'co_id', 'p' => 'p_id', 'l' => 'pl_id', 'n' => 'cu'] as $short => $full) {
                if (isset($type[$short])) $type[$full] = $type[$short];
            }
        }

        if (($type['type'] ?? '') === 'adminC') {
            $type['k'] = ['sys' => 'system_type', 'gb' => 'price_per_gb', 'sub' => 'sub_address', 'def' => 'is_default'][$type['k'] ?? ''] ?? ($type['k'] ?? '');
            if ($type['k'] === 'system_type') $type['v'] = ['pg' => 'pasarguard', 'sx' => 'sanaie'][$type['v'] ?? ''] ?? ($type['v'] ?? '');
        }
        $callbackType = (string) ($type['type'] ?? '');
        if (str_starts_with(strtolower($callbackType), 'admin') && !$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        if (array_key_exists('action', $type)) {
            switch ($type['action']) {
                case 'delete':
                    $this->deleteChat();
                    $this->method = 'toUser';
                    break;
            }
        }

        $this->updatePath($type['type']);

        $telData = new TelegramData();
        $telData->data = json_encode($this->telData);
        $telData->tel_id = $this->chatId;
        $telData->path = $type['type'];
        $telData->types = json_encode($type);
        $telData->save();
        switch ($type['type']) {
            case 'adminOC': return $this->adminOrderCountry($type);
            case 'adminC': return $this->adminCatalog($type);
            case 'adminN': return $this->adminNetwork($type);
            case 'adminS': return $this->adminSettings($type);
            case 'adminHealth': return $this->adminHealth($type);
            case 'adminServiceHelp': return $this->adminServiceHelp($type);
            case 'adminReceipts': return $this->adminReceipts($type);
            case 'adminReceipt': return $this->adminReceipt($type);
            case 'adminSI': return $this->adminUserSellerChangeInbound($type);
            case 'adminPanels': return $this->adminPanels($type);
            case 'adminCustomerLoyalty': return $this->adminCustomerLoyalty($type);
            case 'adminCustomerDiscount': return $this->adminCustomerDiscount($type);
            case 'adminCustomerDiscountClear': return $this->adminCustomerDiscountSave($type);
            // all access
            case 'home':
                return $this->home($type);
                break;
            case 'checkUserIsJoined':
                return $this->checkUserIsJoined($type);
                break;
            case 'clientService':
                return $this->clientService($type);
                break;
            case 'clientSelectCountry':
                return $this->clientSelectCountry($type);
                break;
            case 'CSP':
            case 'clientSelectPlan':
                return $this->clientSelectPlan($type);
                break;
            case 'clientSelectExtra':
                // Old Telegram messages may still point to the removed extra-volume step.
                return $this->clientSelectCount($type);
                break;
            case 'clientSelectCount':
            case 'CSC':
                return $this->clientSelectCount($type);
                break;
            case 'CLN':
            case 'clientSelectName':
                return $this->clientSelectName($type);
                break;
            case 'clientFinalStep':
                return $this->clientFinalStep($type);
                break;
            case 'paymentCartBeCart':
                return $this->paymentCartBeCart($type);
                break;
            case 'paymentSendReceipt':
                return $this->paymentSendReceipt($type);
                break;
            case 'paymentWallet':
                return $this->paymentWallet($type);
                break;
            case 'paymentCrypto':
                return $this->sendTemporaryMessage('پرداخت کریپتو فعلاً فعال نیست.');
                break;

            // Profile
            case "profile":
                $this->profile($type);
                break;
            case "addFund":
                $this->addFund($type);
                break;
            case "addFundStepOne":
                $this->addFundStepOne($type);
                break;
            case "addFundStepTwo":
                $this->addFundStepTwo($type);
                break;
            case "addFundCustomAmount":
                $this->addFundCustomAmount($type);
                break;
            case "clientWalletTransactions":
                return $this->clientWalletTransactions($type);
                break;

            // Order
            case "clientOrders":
                return $this->clientOrders($type);
                break;
            case "clientSingleOrder":
                return $this->clientSingleOrder($type);
                break;
            case "clientOrderTransactions":
                return $this->clientOrderTransactions($type);
                break;
            case "clientChangeConfigName":
                $this->method = 'toUser';
                return $this->clientChangeConfigName($type);
                break;
            case "clientChangeConfigUid":
                return $this->clientChangeConfigUid($type);
                break;
            case "clientRenewOrder":
                return $this->clientRenewOrder($type);
                break;
            case "clientSubmitRenew":
                return $this->clientSubmitRenew($type);
                break;

            case "clientBuyExtra":
                return $this->clientBuyExtra($type);
                break;
            case "clientSubmitExtra":
                return $this->clientSubmitExtra($type);
                break;

            // Seller Access

            // Admin Panel Admin Access

            case "admin-home":
                return $this->adminMenu($type);
                break;

            case "adminPanelMenu":
                return $this->adminPanelMenu($type);
                break;
            case "admin-panels":
                return $this->adminPanels($type);
                break;
            case "adminCreatePanel":
                return $this->adminCreatePanel($type);
                break;
            case "adminPanelDetail":
                return $this->adminPanelDetail($type);
                break;
            case "adminEditPanel":
                return $this->adminEditPanel($type);
                break;
            case "adminUpdatePanel":
                return $this->adminUpdatePanel($type);
                break;
            case "adminConnectPanel":
                return $this->adminConnectPanel($type);
                break;
            case "adminGetInbounds":
                return $this->adminGetInbounds($type);
                break;
            case "adminPanelDeleteDetail":
                return $this->adminPanelDeleteDetail($type);
                break;
            case "adminPanelDeleteSubmit":
                return $this->adminPanelDeleteSubmit($type);
                break;
            case "adminPasarGuardSellSetting":
                return $this->adminPasarGuardSellSetting($type);
                break;

            case "adminUserList":
                return $this->adminUserList($type);
                break;
            case "adminUserSearch":
                return $this->adminUserSearch($type);
                break;
            case "adminUserDetail":
                return $this->adminUserDetail($type);
                break;
            case "adminUserBalance":
                return $this->adminUserBalance($type);
                break;
            case "adminWalletTransactions":
            case "adminUserTransactions":
                return $this->adminWalletTransactions($type);
                break;
            case "adminUserBalanceAction":
                return $this->adminUserBalanceAction($type);
                break;
            case "adminUserSettings":
                return $this->adminUserSettings($type);
                break;
            case "adminUserIsAdmin":
                return $this->adminUserIsAdmin($type);
                break;
            case "adminUserIsSeller":
                return $this->adminUserIsSeller($type);
                break;
            case "adminUserSellerDiscount":
                return $this->adminUserSellerDiscount($type);
                break;
            case "adminUserSellerInbounds":
                return $this->adminUserSellerInbounds($type);
                break;
            case "adminUserSellerChangeInbound":
                return $this->adminUserSellerChangeInbound($type);
                break;
            case "adminToggleUserStatus":
                return $this->adminToggleUserStatus($type);
                break;

            case "adminPlans":
                return $this->adminPlans($type);
                break;
            case "adminPlanCreate":
                return $this->adminPlanCreate($type);
                break;
            case "adminPlanDetail":
                return $this->adminPlanDetail($type);
                break;
            case "adminEditPlan":
                return $this->adminEditPlan($type);
                break;
            case "adminUpdatePlan":
                return $this->adminUpdatePlan($type);
                break;
            case "adminPlanDeleteDetail":
                return $this->adminPlanDeleteDetail($type);
                break;
            case "adminPlanDeleteSubmit":
                return $this->adminPlanDeleteSubmit($type);
                break;

            case "adminSetting":
                return $this->adminSetting($type);
                break;
            case "adminSettingSell":
                return $this->adminSettingSell($type);
                break;
            case "adminToggleSetting":
                return $this->adminToggleSetting($type);
                break;
            case "adminSettingCommission":
                return $this->adminSettingCommission($type);
                break;
            case "adminSettingCommissionText":
                return $this->adminSettingCommissionText($type);
                break;
            case "adminPaymentSetting":
                return $this->adminPaymentSetting($type);
                break;
            case "adminCartBeCartStatus":
                return $this->adminCartBeCartStatus($type);
                break;
            case "adminCartBeCartRandom":
                return $this->adminCartBeCartRandom($type);
                break;
            case "adminCartSetting":
                return $this->adminCartSetting($type);
                break;

            case "adminBotSetting":
                return $this->adminBotSetting($type);
                break;
            case "adminChangeSetting":
                return $this->adminChangeSetting($type);
                break;
            case "adminChangeSettingSubmit":
                return $this->adminChangeSettingSubmit($type);
                break;
            case "adminSettingChangeValue":
                return $this->adminSettingChangeValue($type);
                break;

            case "adminCountries":
                return $this->adminCountries($type);
                break;
            case "adminCountriesCreate":
                return $this->adminCountriesCreate($type);
                break;
            case "adminCountriesDetail":
                return $this->adminCountriesDetail($type);
                break;
            case "adminCountriesEdit":
                return $this->adminCountriesEdit($type);
                break;
            case "adminCountriesUpdate":
                return $this->adminCountriesUpdate($type);
                break;

            case "adminService":
                return $this->adminService($type);
                break;
            case "adminServiceCreate":
                return $this->adminServiceCreate($type);
                break;
            case "adminServiceDetail":
                return $this->adminServiceDetail($type);
                break;
            case "adminServiceEdit":
                return $this->adminServiceEdit($type);
                break;
            case "adminServiceUpdate":
                return $this->adminServiceUpdate($type);
                break;
            case "adminServiceDeleteDetail":
                return $this->adminServiceDeleteDetail($type);
                break;
            case "adminServiceDeleteSubmit":
                return $this->adminServiceDeleteSubmit($type);
                break;

            case "adminExtraBandwidths":
                return $this->adminExtraBandwidths($type);
                break;
            case "adminExtraBandwidthsCreate":
                return $this->adminExtraBandwidthsCreate($type);
                break;
            case "adminExtraBandwidthsDetail":
                return $this->adminExtraBandwidthsDetail($type);
                break;
            case "adminExtraBandwidthsEdit":
                return $this->adminExtraBandwidthsEdit($type);
                break;
            case "adminExtraBandwidthsUpdate":
                return $this->adminExtraBandwidthsUpdate($type);
                break;
            case "adminExtraBandwidthsDelete":
                return $this->adminExtraBandwidthsDelete($type);
                break;
            case "adminExtraBandwidthsDeleteSubmit":
                return $this->adminExtraBandwidthsDeleteSubmit($type);
                break;

            case "adminCartList":
                return $this->adminCartList($type);
                break;
            case "adminCartCreate":
                return $this->adminCartCreate($type);
                break;
            case "adminCartDetail":
                return $this->adminCartDetail($type);
                break;
            case "adminCartEdit":
                return $this->adminCartEdit($type);
                break;
            case "adminCartUpdate":
                return $this->adminCartUpdate($type);
                break;
            case "adminCartBeCartText":
                return $this->adminCartBeCartText($type);
                break;

            case "adminRejectCartReceipt":
                return $this->adminRejectCartReceipt($type);
                break;
            case 'adminRetryPayment':
                return $this->adminRetryPayment($type);
            case 'adminUserPayments':
                return $this->adminUserPayments($type);
            case "adminConfirmCartReceipt":
                return $this->adminConfirmCartReceipt($type);
                break;

            case "adminInbounds":
                return $this->adminInbounds($type);
                break;
            case "adminInboundList":
                return $this->adminInboundList($type);
                break;
            case "adminPasarGuardGroups":
                return $this->adminPasarGuardGroups($type);
                break;
            case "AdminPGGDA":
                return $this->adminPasarGuardGroupDetail($type);
                break;
            case "adminPasarGuardGroupsEdit":
                return $this->adminPasarGuardGroupsEdit($type);
                break;
            case "adminPasarGuardGroupsUpdate":
                return $this->adminPasarGuardGroupsUpdate($type);
                break;
            case "adminToggleInboundStatus":
                return $this->adminToggleInboundStatus($type);
                break;
            case "adminPGSellChangeStatus":
                return $this->adminPGSellChangeStatus($type);
                break;
            case "adminPGSellChangePercent":
                return $this->adminPGSellChangePercent($type);
                break;

            case "adminChargeAmount":
                return $this->adminChargeAmount($type);
                break;
            case "adminChargeAmountAdd":
                return $this->adminChargeAmountAdd($type);
                break;
            case "adminChargeAmountDelete":
                return $this->adminChargeAmountDelete($type);
                break;

            case "adminOrdersList":
                return $this->adminOrdersList($type);
                break;
            case "adminOrderSearch":
                return $this->adminOrderSearch($type);
                break;
            case "adminOrderSingle":
                return $this->adminOrderSingle($type);
                break;
            case "adminOrderTransactions":
                return $this->adminOrderTransactions($type);
                break;
            case "adminOrderChangeBw":
                return $this->adminOrderChangeBw($type);
                break;
            case "adminOrderChangeTime":
                return $this->adminOrderChangeTime($type);
                break;
            case "adminOrderShowCode":
                return $this->adminOrderShowCode($type);
                break;

            case "ipsvp":
                return $this->ipsvp($type);
                break;
            case "connectAccount":
                return $this->connectAccount($type);
                break;
            default:
                return $this->sendTemporaryMessage('این گزینه قدیمی یا نامعتبر است؛ منو را با /start دوباره باز کنید.');
        }

//        } catch (\Exception $exception) {
//            $this->telData['errors'] = $exception->getMessage() . '-LINE:' . $exception->getLine();
//            $telData = new TelegramData();
//            $telData->data = json_encode($this->telData);
//            $telData->tel_id = $this->chatId;
//            $telData->path = 'error';
//            $telData->types = isset($type) ? json_encode($type) : '';
//            $telData->save();
//        }
    }

    protected function NormalTextAction()
    {

        $telData = new TelegramData();
        $telData->data = json_encode($this->telData);
        $telData->tel_id = $this->chatId;
        $telData->path = $this->text;
        $telData->save();
        $this->method = 'toUser';

        if (str_starts_with($this->text, '/connectAccount')) {
            $parts = preg_split('/\s+/', trim($this->text));
            $code = $parts[1] ?? null;
            return $this->connectAccount(['code' => $code]);
        }

        $setting = Setting::where('key', 'channel-join')->first();
        if (!$this->isAdmin && !is_null($setting) && $setting->value == 1) {
            $this->ifUserIsJoined();
            if (!$this->isJoined) {
                return $this->joinFirst();
            }
        }

        switch ($this->text) {
            case '/start':
                $this->updatePath('start');
                if ($this->isAdmin) {
                    return $this->adminMenu(['id' => null]);
                }
                return $this->home();
                break;
            case '/connectAccount':
                return $this->connectAccount();
                break;
            case '/services':
                $this->updatePath('clientService');
                return $this->clientService();
                break;
            case "/profile":
                $this->updatePath('profile');
                $this->profile();
                break;
            default:
                $this->checkPath();
                break;
        }
    }

    protected function checkPath()
    {
        $user = $this->user;

        if (str_starts_with(strtolower((string) $user->path), 'admin') && !$this->isAdmin) return $this->denyAdminAccess();
        switch ($user->path) {
            case 'adminCatalogSave': return $this->adminCatalogSave();
            case 'adminSettingsSave': return $this->adminSettingsSave();
            case 'adminAllCountryPercent': return $this->adminAllCountryPercent();
            case 'adminCustomerLoyaltySave': return $this->adminCustomerLoyaltySave();
            case 'adminCustomerDiscountSave': return $this->adminCustomerDiscountSave();
            case 'adminUpdatePanel':
                return $this->adminUpdatePanel();
                break;
            case 'adminUpdatePlan':
                return $this->adminUpdatePlan();
                break;
            case 'adminUserList':
                $type['search'] = $this->text;
                return $this->adminUserList($type);
                break;
            case 'adminOrdersList':
                $type['search'] = $this->text;
                return $this->adminOrdersList($type);
                break;
            case 'adminUserBalanceActionBalance':
                $type['search'] = $this->text;
                return $this->adminUserBalanceActionBalance($type);
                break;
            case 'adminUserSellerDiscountAmount':
                $type['search'] = $this->text;
                return $this->adminUserSellerDiscountAmount($type);
                break;
            case 'adminSettingCommissionTextEdit':
                return $this->adminSettingCommissionTextEdit();
                break;
            case 'adminSettingCommission':
                return $this->adminSettingCommissionEdit();
                break;
            case 'adminCountriesUpdate':
                return $this->adminCountriesUpdate();
                break;
            case 'adminServiceUpdate':
                return $this->adminServiceUpdate();
                break;
            case 'adminExtraBandwidthsUpdate':
                return $this->adminExtraBandwidthsUpdate();
                break;
            case 'adminCartUpdate':
                return $this->adminCartUpdate();
                break;
            case 'adminCartBeCartTextUpdate':
                return $this->adminCartBeCartTextUpdate();
                break;
            case 'adminChangeSettingSubmit':
                $type['value'] = $this->text;
                return $this->adminChangeSettingSubmit($type);
                break;
            case 'clientFinalStep':
                $type['name'] = $this->text;
                return $this->clientFinalStep($type);
                break;
            case 'sendCartBeCartReceipt':
                return $this->paymentSubmitCartBeCartReceipt();
                break;
            case 'clientOrders':
                $type['search'] = $this->text;
                return $this->clientOrders($type);
                break;
            case 'clientChangeConfigNameSubmit':
                $type['name'] = $this->text;
                return $this->clientChangeConfigNameSubmit($type);
                break;
            case 'adminPasarGuardGroupUpdate':
                $type['name'] = $this->text;
                return $this->adminNetwork([]);
                break;
            case 'adminChargeAmountSubmit':
                $type['text'] = $this->text;
                return $this->adminChargeAmountSubmit($type);
                break;
            case 'adminOrderChangeBwSubmit':
                $type['text'] = $this->text;
                return $this->adminOrderChangeBwSubmit($type);
                break;
            case 'adminOrderChangeTimeSubmit':

                $type['text'] = $this->text;
                return $this->adminOrderChangeTimeSubmit($type);
                break;
            case 'addFundCustomAmountSubmit':
                $type['amount'] = $this->text;
                return $this->addFundCustomAmountSubmit($type);
                break;
            case 'disabled':
                return $this->botIsNotActive();
                break;
            case 'adminPGSellChangePercentSubmit':
                return $this->adminPGSellChangePercentSubmit();
                break;
        }
    }

    protected function botIsNotActive()
    {
        $text = headTitle('اطلاعیه');
        $text .= "👋 کاربر گرامی

در حال حاضر امکان ثبت نام کاربر جدید وجود ندارد.

⏳ به محض فعال شدن مجدد ثبت نام، از طریق ربات به شما اطلاع رسانی خواهد شد.

از صبر و شکیبایی شما سپاسگزاریم 🙏";
        $data = [
            'chat_id' => $this->chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
        ];
        return $this->sendMessage($data, 'message');
    }

    protected function accountIsDisabled()
    {
        $text = headTitle('اطلاعیه');
        $text .= "👋 کاربر گرامی
حساب کاربری شما غیرفعال شده است.";
        $data = [
            'chat_id' => $this->chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
        ];
        return $this->sendMessage($data, 'message');
    }

    protected function checkChatMember()
    {
        $customData = $this->customData;

        if (
            $customData['oldStatus'] == 'member' &&
            $customData['newStatus'] == 'kicked'
        ) {
            User::where('tel_id', (string) $this->chatId)
                ->update([
                    'status' => -2
                ]);
        }
        if (
            $customData['oldStatus'] == 'kicked' &&
            $customData['newStatus'] == 'member'
        ) {
            User::where('tel_id', (string) $this->chatId)
                ->update([
                    'status' => 1
                ]);
        }
    }


    // Functions
    private function checkUser()
    {
        // In a group/channel callback, chat.id belongs to the conversation while
        // from.id identifies the person who actually pressed the button.
        // Bind this VARCHAR identity as text so MySQL does not coerce legacy IDs.
        $telegramUserId = (string) ($this->actorId ?? $this->chatId);
        $user = User::where('tel_id', $telegramUserId)->first();
        if (is_null($user)) {
            $setting = Setting::where('key', 'join-bot')->first();

            $path = 'disabled';
            $status = -3;
            if ($setting->value == 1) {
                $path = 'start';
                $status = 1;
            }
            $firstName = null;
            $lastName = null;
            $username = null;

            if (array_key_exists('message', $this->telData)) {
                $firstName = array_key_exists('first_name', $this->telData['message']['from']) ? $this->telData['message']['from']['first_name'] : null;
                $lastName = array_key_exists('last_name', $this->telData['message']['from']) ? $this->telData['message']['from']['last_name'] : null;
                $username = array_key_exists('username', $this->telData['message']['from']) ? $this->telData['message']['from']['username'] : null;
            } elseif (array_key_exists('callback_query', $this->telData)) {
                $callbackUser = $this->telData['callback_query']['from'] ?? [];
                $firstName = $callbackUser['first_name'] ?? null;
                $lastName = $callbackUser['last_name'] ?? null;
                $username = $callbackUser['username'] ?? null;
            }

            $user = new User();
            $user->first_name = $firstName;
            $user->last_Name = $lastName;
            $user->username = $username;
            $user->tel_id = $telegramUserId;
            $user->path = $path;
            $user->balance = 0;
            $user->status = $status;
            $user->save();
        }
        $this->user = $user;
    }

    private function ifUserIsJoined()
    {
        $channel_id = Setting::where('key', 'channel_id')->first();
        if (!is_null($channel_id)) {
            if ($channel_id->value != 0) {
                $data = [
                    'chat_id' => $channel_id->value,
                    'user_id' => $this->chatId,
                ];
                $result = $this->telegramSdk->getChatMember($data);
                $status = $result['result']['status'] ?? null;
                if (!$result['ok']) {
                    return $this->ifUserIsJoined();
                }
                if (in_array($status, ['member', 'administrator', 'creator'])) {
                    return $this->isJoined = true;
                }
            }
        }
        return $this->isJoined = false;
    }

    private function checkUserIsJoined()
    {
        $this->ifUserIsJoined();
        if (!$this->isJoined) {
            return $this->telegramSdk->answerCallback([
                'callback_query_id' => $this->callbackId,
                'text' => "لطفا ابتدا وارد کانال شوید.",
                'show_alert' => true,
                'cache_time' => 1,
            ]);
        }
        $this->method = 'edit';
        $this->updatePath('start');
        return $this->home();
    }

    protected function joinFirst()
    {
        $channel_id = Setting::where('key', 'channel_id')->first();
        $channel_id = str_replace(['https://t.me/', 'http://t.me/', '@'], '', $channel_id->value);

        $text = headTitle('اطلاعیه');
        $text .= "برای استفاده از ربات لطفا وارد کانال شوید";
        $buttons[][] = ['text' => "کانال", 'url' => "https://t.me/$channel_id"];
        $buttons[][] = ['text' => "عضو شدم", 'callback_data' => "type=checkUserIsJoined"];

        $data = [
            'chat_id' => $this->chatId,
            'text' => $text,
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons
            ]),
            'parse_mode' => 'HTML',
        ];
        $this->method = 'toUser';
        return $this->sendMessage($data, 'message');

    }

    private function createInlineKeyboard(array $rows): array
    {
        $keyboard = ['inline_keyboard' => []];

        foreach ($rows as $rowButtons) {

            $row = [];

            foreach ($rowButtons as $button) {

                $btn = [
                    'text' => $button['key']
                ];

                switch ($button['type']) {

                    case 'callback_data':
                        $btn['callback_data'] = $button['data'];
                        break;

                    case 'url':
                        $btn['url'] = $button['data'];
                        break;

                    case 'web_app':
                        $btn['web_app'] = ['url' => $button['data']];
                        break;
                }

                $row[] = $btn;
            }

            $keyboard['inline_keyboard'][] = $row;
        }

        return $keyboard;
    }

    private function sendMessage($data, $messageMethod)
    {
        if (isset($data['reply_markup'])) {
            $markup = is_string($data['reply_markup'])
                ? json_decode($data['reply_markup'], true)
                : $data['reply_markup'];
            if (is_array($markup) && isset($markup['inline_keyboard'])) {
                $markup['inline_keyboard'] = app(BotKeyboardLayout::class)->compact($markup['inline_keyboard']);
                $data['reply_markup'] = json_encode($markup);
            }
        }
        if (is_null($messageMethod)) {
            $messageMethod = 'message';
        }

        if ($messageMethod == 'message') {
            if ($this->method == 'edit') {
                $data['message_id'] = $this->messageId;
                $result = $this->telegramSdk->editMessage($data);
                if (empty($result['ok'])) {
                    $description = strtolower((string) ($result['description'] ?? ''));
                    if (str_contains($description, 'message is not modified')) return $this->telegramSdk->answerCallback(['callback_query_id' => $this->callbackId]);
                    if (str_contains($description, 'message to edit not found') || str_contains($description, "message can't be edited")) {
                        unset($data['message_id']);
                        return $this->telegramSdk->sendMessage($data);
                    }
                    Log::warning('Telegram menu update failed', ['error_code' => $result['error_code'] ?? null, 'path' => $this->user->path]);
                    if ($this->callbackId) $this->telegramSdk->answerCallback(['callback_query_id' => $this->callbackId, 'text' => 'نمایش منو انجام نشد؛ با /start دوباره باز کنید.', 'show_alert' => true]);
                } elseif ($this->callbackId) $this->telegramSdk->answerCallback(['callback_query_id' => $this->callbackId]);
                return $result;
            } elseif ($this->method == 'temp') {
                return $this->telegramSdk->sendMessage($data);
            } elseif ($this->method == 'toUser') {
                return $this->telegramSdk->sendMessage($data);
            } else {
                $this->deleteChat();
                return $this->telegramSdk->sendMessage($data);
            }
        } elseif ($messageMethod == 'photo') {
            $this->deleteChat();
            $this->telegramSdk->sendPhoto($data);
        }
    }

    private function sendTemporaryMessage($text)
    {
        $data = [
            'chat_id' => $this->chatId,
            'text' => headTitle('نتیجهٔ درخواست').$text,
            'parse_mode' => 'HTML',
        ];

        $this->method = 'temp';
        $result = $this->sendMessage($data, 'message');

        if (!empty($result['ok'])) {
            sleep(5);
            $this->messageId = $result['result']['message_id'];
            $this->deleteChat();
        }

        return;
    }

    private function deleteChat()
    {
        $data = [
            'chat_id' => $this->chatId,
            'message_id' => $this->messageId
        ];
        $this->telegramSdk->deleteMessage($data);
    }

    private function escapeHtml(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function sendAdminPaymentReceipt(Payment $payment, string $state, $channelId = null): array
    {
        $payment->refresh();
        $edit = $payment->method === 'cart-be-cart';
        $receipt = $payment->detail['fulfillment']['receipt'] ?? [];
        $channelId = $edit
            ? ($receipt['chat_id'] ?? $this->chatId)
            : ($channelId ?: Setting::where('key', 'cart_be_cart_id')->value('value') ?: User::where('is_admin', 1)->value('tel_id'));
        if (!$channelId) return ['ok' => false];

        $photo = $edit && ($receipt['is_photo'] ?? $this->isPhoto);
        $parts = app(PaymentReceiptFormatter::class)->parts($payment, $state, $photo ? 1024 : 4096);
        $body = array_shift($parts);
        $params = [
            'chat_id' => $channelId,
            'parse_mode' => 'HTML',
            'reply_markup' => in_array($state, ['processing', 'needs_review'], true)
                ? $this->retryPaymentKeyboard($payment) : json_encode(['inline_keyboard' => []]),
        ];
        if ($edit) {
            $params['message_id'] = $receipt['message_id'] ?? $this->messageId;
            $result = $photo
                ? $this->telegramSdk->editCaption($params + ['caption' => $body])
                : $this->telegramSdk->editMessage($params + ['text' => $body]);
        } else {
            $result = $this->telegramSdk->sendMessage($params + ['text' => $body]);
        }
        if ($edit && empty($result['ok']) && !str_contains($result['description'] ?? '', 'message is not modified')) {
            unset($params['message_id']);
            $result = $this->telegramSdk->sendMessage($params + ['text' => $body]);
            if (!empty($result['ok']) && !empty($result['result']['message_id'])) {
                $detail = $payment->detail ?? [];
                $detail['fulfillment']['receipt'] = ['chat_id' => $channelId,
                    'message_id' => $result['result']['message_id'], 'is_photo' => false];
                $payment->detail = $detail;
                $payment->save();
            }
        }
        $this->sendReceiptContinuation($payment, $parts, $channelId);
        return $result;
    }

    private function sendReceiptContinuation(Payment $payment, array $parts, $channelId): void
    {
        foreach ($parts as $part) {
            $this->telegramSdk->sendMessage([
                'chat_id' => $channelId,
                'text' => headTitle("🧾 ادامهٔ رسید #{$payment->id}") . $part,
                'parse_mode' => 'HTML',
            ]);
        }
    }

    private function cardShebaLine(mixed $sheba): string
    {
        $sheba = trim((string) $sheba);

        return $sheba === ''
            ? ''
            : '🏦 شماره شبا: <code>' . $this->escapeHtml($sheba) . "</code>\n";
    }

    private function cardNumberLine(mixed $cardNumber): string
    {
        $cardNumber = trim((string) $cardNumber);

        return $cardNumber === ''
            ? ''
            : '💳 شماره کارت: <code>' . $this->escapeHtml($cardNumber) . "</code>\n";
    }

    private function paymentOrderRemark(Payment $payment): ?string
    {
        $detail = is_array($payment->detail)
            ? $payment->detail
            : (json_decode((string) $payment->detail, true) ?: []);
        $remark = trim((string) ($detail['remark'] ?? ''));
        if ($remark !== '') {
            return $remark;
        }

        if (!in_array((string) $payment->type, ['2', '3', 'renew', 'extra'], true)) {
            return null;
        }

        return Orders::botManaged()->where('id', $payment->order_id)
            ->where('user_id', $payment->user_id)
            ->value('remark');
    }

    private function orderTransactionsQuery(Orders $order)
    {
        return Payment::query()->forOrderHistory($order);
    }

    private function walletTransactionsQuery(User $user)
    {
        return Payment::query()->forWalletHistory($user);
    }

    private function transactionTypeLabel(Payment $payment): string
    {
        return match ((string) $payment->method) {
            'admin_credit' => 'شارژ دستی کیف پول',
            'admin_debit' => 'کسر دستی از کیف پول',
            default => app(WpSyncService::class)->paymentTypeLabel($payment->type),
        };
    }

    private function transactionStatusMeta(Payment $payment): array
    {
        return match ((string) $payment->status) {
            '1', 'approved' => ['icon' => '✅', 'label' => 'تأیید شده'],
            '0', 'pending' => ['icon' => '⏳', 'label' => 'در انتظار بررسی'],
            '-1', 'rejected' => ['icon' => '❌', 'label' => 'رد شده'],
            '-2', 'refunded' => ['icon' => '↩️', 'label' => 'برگشت به کیف پول'],
            default => ['icon' => 'ℹ️', 'label' => (string) $payment->status],
        };
    }

    private function transactionSelectionLabel(Payment $payment): ?string
    {
        $detail = is_array($payment->detail)
            ? $payment->detail
            : (json_decode((string) $payment->detail, true) ?: []);

        $planId = (int) ($detail['plan-id'] ?? 0);
        if ($planId > 0) {
            $plan = Plans::find($planId);
            if ($plan) {
                return "تعرفه: {$plan->name} | {$plan->bandwidth} گیگ | {$plan->days} روز";
            }

            return "شناسه تعرفه: {$planId}";
        }

        $extraId = (int) ($detail['extra-id'] ?? 0);
        if ($extraId > 0) {
            $extra = ExtraBandwidth::find($extraId);

            return $extra ? "حجم افزوده: {$extra->name} گیگ" : "شناسه بسته حجم: {$extraId}";
        }

        $note = trim((string) ($detail['note'] ?? ''));

        return $note !== '' ? "توضیح: {$note}" : null;
    }

    private function isWalletDebit(Payment $payment): bool
    {
        if ((string) $payment->status === '-2') {
            return false;
        }

        if ((string) $payment->method === 'admin_debit') {
            return true;
        }

        return (string) $payment->method === 'wallet'
            && !in_array((string) $payment->type, ['4', 'wallet', 'wallet_charge', 'admin_credit'], true);
    }

    private function refundPaymentToWallet(Payment $payment, User $targetUser, string $reason): bool
    {
        return DB::transaction(function () use ($payment, $targetUser, $reason) {
            $lockedPayment = Payment::where('id', $payment->id)->lockForUpdate()->first();
            $lockedUser = User::where('id', $targetUser->id)->lockForUpdate()->first();
            if (
                !$lockedPayment
                || !$lockedUser
                || (int) $lockedPayment->user_id !== (int) $lockedUser->id
                || (string) $lockedPayment->status !== '1'
            ) {
                return false;
            }

            $before = (int) $lockedUser->balance;
            $lockedUser->balance = $before + (int) $lockedPayment->price;
            $lockedUser->save();

            $detail = is_array($lockedPayment->detail) ? $lockedPayment->detail : [];
            $detail['refund_reason'] = $reason;
            $detail['refunded_at'] = now()->toDateTimeString();
            $detail['wallet_balance_before_refund'] = $before;
            $detail['wallet_balance_after_refund'] = (int) $lockedUser->balance;
            $lockedPayment->status = -2;
            $lockedPayment->detail = $detail;
            $lockedPayment->save();

            return true;
        });
    }

    private function formatTransactionEntry(Payment $payment, bool $admin = false, bool $wallet = false): string
    {
        $detail = is_array($payment->detail)
            ? $payment->detail
            : (json_decode((string) $payment->detail, true) ?: []);
        $status = $this->transactionStatusMeta($payment);
        $type = $this->escapeHtml($this->transactionTypeLabel($payment));
        $method = $this->escapeHtml(app(WpSyncService::class)->paymentMethodLabel($payment->method));
        $amountPrefix = $wallet ? ($this->isWalletDebit($payment) ? '➖' : '➕') : '💰';
        $createdAt = $payment->created_at?->format('Y-m-d H:i') ?? 'نامشخص';
        $updatedAt = $payment->updated_at?->format('Y-m-d H:i') ?? 'نامشخص';
        $remark = $this->paymentOrderRemark($payment);
        $selection = $this->transactionSelectionLabel($payment);

        $text = "{$status['icon']} <b>تراکنش #{$payment->id}</b> — {$type}\n";
        if ($remark !== null) {
            $text .= "🏷 ریمارک: <code>" . $this->escapeHtml($remark) . "</code>\n";
        }
        $text .= "{$amountPrefix} مبلغ: <code>" . number_format((float) $payment->price) . "</code> تومان\n";
        $text .= "💳 روش: {$method}\n";
        $text .= "📌 وضعیت: {$status['label']}\n";
        if ($selection !== null) {
            $text .= "🧾 " . $this->escapeHtml($selection) . "\n";
        }

        if ($admin) {
            $text .= "👤 شناسه کاربر: <code>{$payment->user_id}</code>\n";
            $text .= "📦 شناسه مرجع سفارش: <code>" . ((int) $payment->order_id ?: '—') . "</code>\n";
            $text .= "👨‍💻 شناسه ادمین: <code>" . ($payment->admin_id ?: '—') . "</code>\n";
            $text .= "🔖 کد مرجع: <code>" . $this->escapeHtml($payment->ref_id ?: '—') . "</code>\n";
            if (!empty($detail['cart-number'])) {
                $text .= $this->cardNumberLine($detail['cart-number']);
                $text .= $this->cardShebaLine($detail['cart-sheba'] ?? null);
            }
            if (array_key_exists('wallet_balance_before', $detail) || array_key_exists('wallet_balance_after', $detail)) {
                $text .= "💼 موجودی: <code>" . number_format((float) ($detail['wallet_balance_before'] ?? 0))
                    . "</code> ← <code>" . number_format((float) ($detail['wallet_balance_after'] ?? 0)) . "</code>\n";
            }
            if (array_key_exists('wallet_balance_before_refund', $detail) || array_key_exists('wallet_balance_after_refund', $detail)) {
                $text .= "↩️ موجودی پس از برگشت: <code>" . number_format((float) ($detail['wallet_balance_before_refund'] ?? 0))
                    . "</code> ← <code>" . number_format((float) ($detail['wallet_balance_after_refund'] ?? 0)) . "</code>\n";
            }
            if ($payment->expired_at) {
                $text .= "⌛ انقضای پرداخت: <code>{$payment->expired_at->format('Y-m-d H:i')}</code>\n";
            }
            if (!empty($detail['fulfillment']['status'])) {
                $stateLabel = match ($detail['fulfillment']['status']) {
                    'completed' => 'تکمیل شد', 'processing' => 'در حال پردازش', 'refunded' => 'برگشت وجه',
                    default => 'نیاز به پیگیری / تلاش مجدد',
                };
                $text .= "📦 تحویل: {$stateLabel}\n";
            }
            $text .= "🕒 ایجاد: <code>{$createdAt}</code> | بروزرسانی: <code>{$updatedAt}</code>\n";
        } else {
            $text .= "🕒 تاریخ: <code>{$createdAt}</code>\n";
        }

        return $text;
    }

    private function sendTransactionsPage($payments, string $title, string $callback, string $backCallback, bool $admin = false, bool $wallet = false)
    {
        $text = headTitle($title);
        if ($payments->isEmpty()) {
            $text .= "تراکنشی برای نمایش وجود ندارد.";
        } else {
            foreach ($payments as $payment) {
                $text .= $this->formatTransactionEntry($payment, $admin, $wallet) . "\n━━━━━━━━━━━━━━━\n";
            }
        }

        $keyboard = [];
        if ($admin) {
            foreach ($payments as $payment) {
                if ($this->canRetryPayment($payment)) {
                    $keyboard[] = [[
                        'text' => "🔄 پیگیری / تحویل مجدد #{$payment->id}",
                        'callback_data' => "type=adminRetryPayment|p_id={$payment->id}",
                    ]];
                }
            }
        }
        $pagination = $this->paginationFooterButton($payments, $payments->currentPage(), $callback);
        if (!empty($pagination)) {
            $keyboard[] = $pagination;
        }
        $keyboard[] = [[
            'text' => '🔙 بازگشت',
            'callback_data' => $backCallback,
        ]];

        return $this->sendMessage([
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $keyboard]),
        ], 'message');
    }

    private function denyAdminAccess()
    {
        if (!$this->callbackId) {
            return $this->telegramSdk->sendMessage([
                'chat_id' => $this->chatId,
                'text' => 'دسترسی غیرمجاز است.',
            ]);
        }

        return $this->telegramSdk->answerCallback([
            'callback_query_id' => $this->callbackId,
            'text' => 'دسترسی غیرمجاز است.',
            'show_alert' => true,
            'cache_time' => 1,
        ]);
    }

    private function countryToFlag($flag)
    {
        $countryCode = strtoupper($flag);
        return mb_chr(ord($countryCode[0]) + 127397)
            . mb_chr(ord($countryCode[1]) + 127397);
    }

    private function updatePath($path)
    {
        $user = $this->user;
        $user->path = $path;
        $user->save();
    }

    private function adminFooterButtons($path = null)
    {
        if ($path == null) {

            return [
                [
                    'text' => '🔙 بازگشت',
                    'callback_data' => 'type=admin-home',
                    'style' => 'danger'
                ],
            ];

        } else {

            return [
                [
                    'text' => '🏠 منو اصلی',
                    'callback_data' => 'type=admin-home',
                    'style' => 'primary'
                ],
                [
                    'text' => '🔙 بازگشت',
                    'callback_data' => $path,
                    'style' => 'danger'
                ],
            ];
        }
    }

    private function ignore()
    {
        return $this->telegramSdk->answerCallback(['callback_query_id' => $this->callbackId]);
    }

    private function clientFooterButtons($path = null)
    {
        if ($path == null) {

            return [
                [
                    'text' => '🔙 بازگشت',
                    'callback_data' => 'type=home',
//                    'style' => 'danger'
                ],
            ];

        } else {

            return [
                [
                    'text' => '🏠 منو اصلی',
                    'callback_data' => 'type=home',
//                    'style' => 'primary'
                ],
                [
                    'text' => '🔙 بازگشت',
                    'callback_data' => $path,
//                    'style' => 'danger'
                ],
            ];
        }
    }

    private function paginationFooterButton($list, $page, $type)
    {
        $pagination = [];

        if ($list->lastPage() > 1) {

            $nextCallback = $prevCallback = 'ignore';
            $nextCallbackStyle = $prevCallbackStyle = 'danger';

            if ($list->currentPage() > 1) {
                $prevCallback = "type=$type|page=" . ($page - 1);
                $prevCallbackStyle = '';

            }

            $pagination[] = [
                'text' => '⬅️ قبلی',
                'callback_data' => $prevCallback,
                'style' => $prevCallbackStyle
            ];

            $pagination[] = [
                'text' => "📄 {$list->currentPage()} / {$list->lastPage()}",
                'callback_data' => 'ignore',
                'style' => 'primary'
            ];

            if ($list->hasMorePages()) {
                $nextCallback = "type=$type|page=" . ($page + 1);
                $nextCallbackStyle = '';
            }

            $pagination[] = [
                'text' => 'بعدی ➡️',
                'callback_data' => $nextCallback,
                'style' => $nextCallbackStyle
            ];

            return $pagination;
        }
    }

    protected function home($type = null)
    {
        $user = $this->user;
        $homePage = Setting::where('key', 'home-page')->first();
        $supportId = Setting::where('key', 'support_id')->first();

        $buttons[][] = ['text' => "📦 خرید سرویس", 'callback_data' => 'type=clientService', 'style' => 'success'];
        $buttons[] = [
            ['text' => "📑 سفارشات من", 'callback_data' => 'type=clientOrders'],
            ['text' => "💰 شارژ کیف پول", 'callback_data' => 'type=addFund'],
        ];

        $setting = Setting::where('key', 'channel-join')->first();
        if (!is_null($setting) && $setting->value == 1) {
            $this->ifUserIsJoined();
            if (!$this->isJoined) {
                return $this->joinFirst();
            }
        }
        if (!is_null($supportId) && !is_null($supportId->value)) {
            $buttons[] = [
                ['text' => "👤 حساب کاربری", 'callback_data' => 'type=profile'],
                ['text' => "🌐 پشتیبانی", 'url' => "https://t.me/$supportId->value"],
            ];
        } else {
            $buttons[] = [
                ['text' => "👤 حساب کاربری", 'callback_data' => 'type=profile'],
            ];
        }


        if ($user->is_admin) {
            $buttons[] = [
                ['text' => "پنل مدیریت", 'callback_data' => 'type=admin-home'],
            ];
        }

        if (!is_null($homePage) && !is_null($homePage->value)) {
            $text = $this->escapeHtml($homePage->value);
        } else {
            $text = "🚀 به ربات ما خوش آمدید

📱 یک پلتفرم کامل برای خرید و مدیریت کانفیگ‌های VPN با سرعت بالا و دسترسی امن به اینترنت آزاد

✨ خدمات ما:
• 🔐 کانفیگ VPN پرسرعت (V2Ray)
• 🌍 سرورهای متنوع از کشورهای مختلف
• ⚡ اتصال پایدار و بدون قطعی
• 📱 مناسب برای موبایل، ویندوز و مک
• 🔄 تحویل آنی پس از خرید
• 💰 قیمت مناسب و مقرون‌به‌صرفه
• 📊 پنل مدیریت سفارش‌ها
• 🔒 امنیت بالا و حفظ حریم خصوصی

🔐 چرا ربات ما؟
سریع • امن • پایدار • پشتیبانی ۲۴ ساعته • تحویل فوری

👉 برای شروع، یکی از سرویس‌های زیر را انتخاب کنید:";
        }
        $data = [
            'chat_id' => $this->chatId,
            'text' => headTitle('🏠 منوی اصلی').$text,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons
            ])
        ];
        return $this->sendMessage($data, 'message');
    }

    protected function addFund($data)
    {
        $setting = Setting::where('key', 'channel-join')->first();
        if (!is_null($setting) && $setting->value == 1) {
            $this->ifUserIsJoined();
            if (!$this->isJoined) {
                return $this->joinFirst();
            }
        }

        $cartBeCart = Setting::where('key', 'cart_be_cart')->first();
        if (!is_null($cartBeCart) && $cartBeCart->value == 1) {
            $buttons[][] = ['text' => "📦 کارت به کارت", 'callback_data' => 'type=addFundStepOne|value=Cart'];
        }

        $buttons[][] = ['text' => "📋 لیست تراکنش‌ها", 'callback_data' => 'type=clientWalletTransactions'];
        $buttons[][] = ['text' => "برگشت", 'callback_data' => 'type=home',];

        $balance = number_format($this->user->balance);
        $data = [
            'chat_id' => $this->chatId,
            'text' => headTitle('💰 شارژ کیف پول')."موجودی کیف پول: {$balance} تومان",
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons
            ])
        ];
        return $this->sendMessage($data, 'message');
    }

    protected function addFundStepOne($data)
    {
        $method = $data['value'];
        if (!in_array($method, ['Online', 'Cart'], true)) {
            return $this->sendTemporaryMessage('روش پرداخت انتخاب‌شده فعلاً فعال نیست.');
        }

        $setting = Setting::where('key', 'charge_amount')->first();
        if (!is_null($setting) && !empty($setting->value)) {

            $amounts = explode(',', $setting->value);

            $row = [];

            foreach ($amounts as $key => $amount) {

                $amount = number_format(trim($amount));

                if ($amount === '') {
                    continue;
                }

                $row[] = [
                    'text' => "💰 {$amount} T",
                    'callback_data' => "type=addFundStepTwo|amount={$amount}|key=$method",
                ];

                // دو ستون در هر ردیف
                if (count($row) == 2) {
                    $keyboard['inline_keyboard'][] = $row;
                    $row = [];
                }
            }

            // اگر تعداد فرد بود
            if (!empty($row)) {
                $keyboard['inline_keyboard'][] = $row;
            }
        }
        $keyboard['inline_keyboard'][][] = [
            'text' => "💰 مبلغ دلخواه",
            'callback_data' => "type=addFundCustomAmount|key=$method",
        ];
        $keyboard['inline_keyboard'][] = $this->clientFooterButtons("type=addFund");

        $data = [
            'chat_id' => $this->chatId,
            'text' => headTitle('💰 انتخاب مبلغ شارژ')."مبلغ مورد نظر را انتخاب کنید.",
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode($keyboard)
        ];
        return $this->sendMessage($data, 'message');
    }

    protected function addFundStepTwo($data)
    {
        $key = $data['key'];
        $amount = $data['amount'];

        switch ($key) {
            case "Online":
                return $this->addFundOnline($data);
                break;
            case "Cart":
                return $this->addFundCart($data);
                break;
            default:
                return $this->sendTemporaryMessage('روش پرداخت انتخاب‌شده فعلاً فعال نیست.');
        }
    }

    protected function addFundCustomAmount($data)
    {
        $key = $data['key'];
        if (!in_array($key, ['Online', 'Cart'], true)) {
            return $this->sendTemporaryMessage('روش پرداخت انتخاب‌شده فعلاً فعال نیست.');
        }

        $user = $this->user;
        $tel_detail = $user->tel_detail;
        $tel_detail['add-fund-method'] = $key;
        $user->tel_detail = $tel_detail;
        $user->save();

        $this->updatePath('addFundCustomAmountSubmit');

        $keyboard['inline_keyboard'][] = $this->clientFooterButtons("type=addFund");

        $data = [
            'chat_id' => $this->chatId,
            'text' => headTitle('💰 مبلغ دلخواه شارژ')."لطفا مبلغ مورد نظر را به تومان وارد کنید.",
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode($keyboard)
        ];
        return $this->sendMessage($data, 'message');
    }

    protected function addFundCustomAmountSubmit($data)
    {
        $validate = Validator::make([
            'amount' => $this->text
        ], [
            'amount' => ['required', 'numeric', 'min:1000'],
        ], [
            'amount.required' => '❌ لطفا مقدار تخفیف را وارد کنید.',
            'amount.numeric' => '❌ مقدار باید عددی باشد.',
            'amount.min' => '❌ حداقل مقدار 1000 است.',
        ]);

        if ($validate->fails()) {
            return $this->sendTemporaryMessage($validate->errors()->first());
        }

        $user = $this->user;
        $data['key'] = $user->tel_detail['add-fund-method'];
        $data['amount'] = $this->text;

        return $this->addFundStepTwo($data);

    }

    private function addFundOnline($data)
    {
        return $this->purchaseError('پرداخت آنلاین در این نسخه فعال نیست؛ از کارت به کارت استفاده کنید.');
    }

    private function addFundCart($data)
    {
        if ((int) Setting::where('key', 'cart_be_cart')->value('value') !== 1) return $this->purchaseError('پرداخت کارت به کارت غیرفعال است.');
        $amount = str_replace(',', '', (string) ($data['amount'] ?? ''));
        if (!ctype_digit($amount) || (int) $amount < 1000 || (int) $amount > 2000000000) return $this->purchaseError('مبلغ شارژ باید عدد صحیح بین ۱٬۰۰۰ و ۲٬۰۰۰٬۰۰۰٬۰۰۰ تومان باشد.');
        $this->updatePath('sendCartBeCartReceipt');

        $amount = $data['amount'];
        $random = Setting::where('key', 'cart_be_cart_random')->first();
        $support = Setting::where('key', 'support_id')->first();
        $isRandom = false;
        if (!is_null($random) && $random->value == 1) {
            $isRandom = true;
        }

        if ($isRandom) {
            $ids = Carts::where('status', 1)
                ->orderBy('id', 'desc')
                ->limit(100)
                ->pluck('id');

            $card = $ids->isNotEmpty() ? Carts::find($ids->random()) : null;
        } else {
            $card = Carts::orderby('id', 'desc')
                ->where('status', 1)
                ->where('is_default', 1)
                ->first();
        }
        if (is_null($card)) {
            $card = Carts::orderby('id', 'desc')
                ->where('status', 1)
                ->first();
        }
        if (!$card) return $this->purchaseError('کارت فعالی برای واریز ثبت نشده است؛ با پشتیبانی تماس بگیرید.');
        $user = $this->user;
        $amount = (int)str_replace(',', '', $amount);

        $payment = new Payment();
        $payment->user_id = $user->id;
        $payment->order_id = 0;
        $payment->price = $amount;
        $payment->status = 0;
        $payment->type = 4;
        $payment->expired_at = Carbon::now()->addMinutes(30);
        $payment->detail = [
            'cart-number' => $card->cart,
            'cart-sheba' => $card->sheba,
            'cart-name' => $card->name,
        ];
        $payment->save();

        $user = $this->user;
        $tel_detail = $user->tel_detail;
        $tel_detail['payment-id'] = $payment->id;
        $tel_detail['payment-type'] = 'cart-be-cart';
        $tel_detail['payment-cart-number'] = $card->cart;
        $tel_detail['payment-cart-sheba'] = $card->sheba;
        $tel_detail['payment-cart-name'] = $card->name;

        $user->tel_detail = $tel_detail;
        $user->save();


        $rialAmount = number_format($amount * 10);
        $amount = number_format($amount);
        $cardNumberLine = $this->cardNumberLine($card->cart);
        $cardShebaLine = $this->cardShebaLine($card->sheba);
        $text = headTitle('💳 واریز برای شارژ کیف پول')."درخواست شما ثبت شد.

👝 مبلغ سفارش : <code>{$amount}</code> تومان
🔘 جهت تکمیل سفارش مبلغ فاکتور را به تومان به شماره کارت زیر واریز نموده و پس از واریز تصویر فیش را در همین مرحله برای ربات ارسال نمایید :

{$cardNumberLine}{$cardShebaLine}👤 به نام {$card->name}

در هنگام انتقال، از نوشتن توضیحات انتقال حاوی کلمات یا عبارات حساس مانند «وی‌پی‌ان vpn»، «کانفیگ»، «ویتوری»، «آی‌پی ثابت» و مشابه آن خودداری کنید
درصورت درج هر یک از این کلمات، حساب شما مسدود شده و کیف‌پول شارژ نخواهد شد

⚠️لطفا برای هربار انتقال به شماره کارت ها دقت کنید زیرا ممکن است تغییر کرده باشند
📸پس از واریز وجه، عکس رسید پرداختی خود را در همین قسمت ارسال کنید تا تراکنش شما بررسی و سپس در صورت صحت اطلاعات حساب کاربری تان شارژ شود
🚫تا قبل از ارسال رسید پرداختی از دکمه منو و یا بازگشت استفاده نکنید
⏳زمان بررسی تراکنش های کارت به کارت، بین 5 تا 30 دقیقه خواهد بود

توجه: لطفا از برنامه آپ برای انتقال استفاده نکنید، محدودیت داره

چنانچه در پرداخت خود با مشکل مواجه شدید، به پشتیبانی مراجعه کنید :
📞 @{$support->value}";

        $buttons[] = [
            [
                'text' => '📤 ارسال رسید',
                'callback_data' => "type=paymentSendReceipt|id={$payment->id}"
            ]
        ];
        $buttons[] = $this->clientFooterButtons("type=home");

        $data = [
            'chat_id' => $this->chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons
            ])
        ];
        return $this->sendMessage($data, 'message');

    }

    private function addFundFinal($data)
    {
        $id = $data['id'];
        $payment = Payment::find($id);
        if (!$payment || (string) $payment->type !== '4' || (string) $payment->status !== '1') {
            return $this->sendTemporaryMessage('تراکنش شارژ کیف پول یافت نشد.');
        }

        $targetUser = DB::transaction(function () use ($payment) {
            $lockedPayment = Payment::where('id', $payment->id)->lockForUpdate()->first();
            if (!$lockedPayment) {
                return null;
            }
            $lockedUser = User::where('id', $lockedPayment->user_id)->lockForUpdate()->first();
            if (!$lockedUser) {
                return null;
            }

            $detail = is_array($lockedPayment->detail) ? $lockedPayment->detail : [];
            if (!empty($detail['wallet_credit_applied'])) {
                return $lockedUser;
            }

            $before = (int) $lockedUser->balance;
            $lockedUser->balance = $before + (int) $lockedPayment->price;
            $lockedUser->save();

            $detail['wallet_balance_before'] = $before;
            $detail['wallet_balance_after'] = (int) $lockedUser->balance;
            $detail['wallet_credit_applied'] = true;
            $lockedPayment->detail = $detail;
            $lockedPayment->save();

            return $lockedUser;
        });
        if (!$targetUser) {
            return $this->sendTemporaryMessage('کاربر تراکنش شارژ کیف پول یافت نشد.');
        }
        $payment->refresh();

        $transactionChannel = Setting::where('key', 'cart_be_cart_id')->first();
        $channelId = (!is_null($transactionChannel) && !empty($transactionChannel->value))
            ? $transactionChannel->value
            : optional(User::where('is_admin', 1)->first())->tel_id;

        if (!$channelId) {
            return $this->sendTemporaryMessage('❌ مقصد ارسال رسید یافت نشد.');
        }

        $this->sendAdminPaymentReceipt($payment, 'approved', $channelId);
        $balance = number_format($targetUser->balance);
        $userCaption = headTitle('✅ تأیید شارژ کیف پول')."✅ تراکنش شارژ کیف پول شما با موفقیت تایید شد.\n💰 موجودی فعلی شما: {$balance} تومان";

        $this->method = 'toUser';
        $this->sendMessage([
            'chat_id' => $targetUser->tel_id,
            'text' => $userCaption,
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [
                        [
                            'text' => '📄خرید',
                            'callback_data' => "type=clientService",
                        ]
                    ]
                ]
            ]),

            'parse_mode' => 'HTML',
        ], 'message');
    }

    protected function connectAccount($data = [])
    {
        if((string)$this->chatId!==(string)$this->actorId || (int)$this->chatId<=0)return null;
        $code = $data['code'] ?? null;
        if (!$code) {
            $text = headTitle('اتصال حساب سایت به ربات');
            $text .= "برای اتصال حساب، وارد پنل کاربری سایت شوید، از بخش اطلاعات کاربری کد اتصال بگیرید و بعد این دستور را داخل ربات ارسال کنید:\n\n<code>/connectAccount 123456</code>";
            return $this->sendMessage([
                'chat_id' => $this->chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
            ], 'message');
        }

        try {
            $sync = app(WpSyncService::class);
            $result = $sync->confirmWordPressLink($this->user, (string) $code);
            if (empty($result['ok'])) {
                return $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => '❌ اتصال حساب انجام نشد: ' . ($result['message'] ?? 'کد نامعتبر است.'),
                    'parse_mode' => 'HTML',
                ], 'message');
            }

            $text = headTitle('✅ نتیجهٔ اتصال حساب')."✅ حساب سایت و ربات با موفقیت متصل شد.\n\n";
            $text .= "📱 شماره سایت: <code>{$result['phone']}</code>\n";
            $text .= "📦 سفارش های سایت وارد ربات شد: <code>{$result['orders_count']}</code> مورد\n\n";
            $text .= "از این به بعد سفارش های سایت و ربات و کیف پول بین هر دو بخش قابل مدیریت است.";

            return $this->sendMessage([
                'chat_id' => $this->chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => '📑 سفارشات من', 'callback_data' => 'type=clientOrders'],
                            ['text' => '💰 کیف پول', 'callback_data' => 'type=addFund'],
                        ],
                    ],
                ]),
            ], 'message');
        } catch (\Throwable $e) {
            Log::error('connectAccount failed', ['message' => $e->getMessage(), 'tel_id' => $this->chatId]);
            return $this->sendMessage([
                'chat_id' => $this->chatId,
                'text' => '❌ خطا در اتصال حساب. لطفا چند دقیقه بعد دوباره تلاش کنید.',
                'parse_mode' => 'HTML',
            ], 'message');
        }
    }

    /**
     * Client Area
     */


    protected function clientFinalStep($type)
    {
        $user = $this->user;
        $tel_detail = $user->tel_detail;
        $name = $type['name'] ?? $this->text;
        if (!preg_match('/^[a-zA-Z]{1,32}$/D', (string) $name)) {
            return $this->sendTemporaryMessage(
                'نام باید بین ۱ تا ۳۲ حرف انگلیسی باشد.'
            );
        }

        $selection = $this->purchaseSelection([
            's_id' => $tel_detail['order-service-id'] ?? 0,
            'co_id' => $tel_detail['order-country-id'] ?? 0,
            'p_id' => $tel_detail['order-pasarguard-id'] ?? 0,
            'pl_id' => $tel_detail['order-plan-id'] ?? 0,
            'cu' => $tel_detail['order-count'] ?? 0,
        ], true);
        if (!$selection) return;
        ['service' => $service, 'country' => $country, 'panel' => $pricingPanel, 'plan' => $plan, 'count' => $count] = $selection;
        $service_id = $service->id;
        $country_id = $country?->id ?? 0;
        $pasarGuard_id = $pricingPanel?->id ?? 0;
        $plan_id = $plan->id;
        $extra = null;
        $countryName = $this->escapeHtml($country?->name ?? 'همه کشورها');
        $planPrice = app(OrderPricingService::class)->amount((float) $plan->price, (float) $plan->discount, $pricingPanel);
        try {
            $loyaltyQuote = app(CustomerLoyaltyService::class)->quote($user, (int) $service->id, $planPrice);
        } catch (\RuntimeException $e) {
            return $this->sendTemporaryMessage($e->getMessage());
        }
        $total = $loyaltyQuote['amount'] * $count;
        if ($total < 0 || $total > 2147483647) return $this->purchaseError('مبلغ سفارش خارج از محدوده مجاز است؛ تعداد را کاهش دهید یا با پشتیبانی تماس بگیرید.');
        $loyaltyQuote['unit_amount'] = $loyaltyQuote['amount'];
        $loyaltyQuote['quantity'] = (int) $count;
        $loyaltyQuote['base_amount'] *= $count;
        $loyaltyQuote['amount'] = $total;
        $preOrderData = [
            'service-id' => $service_id,
            'country-id' => $country_id,
            'plan-id' => $plan_id,
            'pasarguard-id' => $pasarGuard_id,
            'extra' => $extra,
            'count' => $count,
            'name' => $name,
            'price' => $total
        ];


        $preOrder = new PreOrder();
        $preOrder->user_id = $user->id;
        $preOrder->data = $preOrderData;
        $preOrder->status = 0;
        $preOrder->count = $count;
        $preOrder->count_left = $count;
        $preOrder->save();

        $payment = new Payment();
        $payment->user_id = $user->id;
        $payment->order_id = $preOrder->id;
        $payment->price = $total;
        $payment->detail = ['customer_loyalty_quote' => $loyaltyQuote];
        $payment->status = 0;
        $payment->type = 1;
        $payment->expired_at = Carbon::now()->addMinutes(30);
        $payment->save();
        $price = number_format($payment->price);

        $text = headTitle('🧾 پیش‌فاکتور خرید');
        $text .= "📦 <b>نوع سرویس:</b> {$this->escapeHtml($service->name)}
🌐 <b>کشور:</b> {$countryName}
🌐 <b>تعرفه:</b> {$this->escapeHtml($plan->name)}
🌐 <b>تعداد:</b> {$count} عدد
💵 <b>مبلغ کل:</b> {$price} تومان
💡 نحوه پرداخت را مشخص کنید:";

        $keyboard[] = [
            [
                'text' => '💰 کیف پول',
                'callback_data' => "type=paymentWallet|id={$payment->id}",
            ],
        ];

        $cartBeCart = Setting::where('key', 'cart_be_cart')->first();
        if (!is_null($cartBeCart) && $cartBeCart->value == 1) {
            $keyboard[] = [
                [
                    'text' => '💳 کارت به کارت',
                    'callback_data' => "type=paymentCartBeCart|id={$payment->id}",
                ],
            ];
        }

        $keyboard[] = [
            [
                'text' => '🔙 بازگشت',
                'callback_data' => "type=CLN|s={$service_id}|c={$country_id}|l={$plan_id}|n={$count}|p={$pasarGuard_id}",
            ],
        ];
        $data = [
            'chat_id' => $this->chatId,
            'text' => rtlMessage(trim($text)),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];
        return $this->sendMessage($data, 'message');

    }

    private function cartReceiptWasSubmitted(Payment $payment): bool
    {
        $detail = is_array($payment->detail)
            ? $payment->detail
            : (json_decode((string) $payment->detail, true) ?: []);
        $submissionState = (string) ($detail['receipt_submission_state'] ?? '');

        if ($submissionState === 'submitted') {
            return true;
        }

        if ($submissionState === 'sending') {
            try {
                $startedAt = Carbon::parse($detail['receipt_submission_started_at'] ?? null);

                return $startedAt->greaterThan(now()->subMinutes(2));
            } catch (\Throwable) {
                return true;
            }
        }

        // Receipts saved before receipt_submission_state was introduced.
        return !empty($detail['receipt_submitted_at']) || !empty($detail['value']);
    }

    private function cartReceiptStatusLabel(Payment $payment): string
    {
        return match ((string) $payment->status) {
            '1' => '✅ تایید شده',
            '-1', 'rejected' => '❌ رد تراکنش',
            '-2' => '↩️ مبلغ برگشت داده شده',
            '0' => $this->cartReceiptWasSubmitted($payment)
                ? '⏳ در حال بررسی'
                : '📤 در انتظار ارسال رسید',
            default => 'ℹ️ وضعیت نامشخص',
        };
    }

    private function sendCartReceiptState(Payment $payment)
    {
        $hasReceipt = $this->cartReceiptWasSubmitted($payment);
        $text = $hasReceipt
            ? "رسید این تراکنش قبلاً ارسال شده است.\n\n"
            : "امکان ارسال رسید برای این تراکنش وجود ندارد.\n\n";
        $text .= "🔢 شماره تراکنش: <code>{$payment->id}</code>\n";
        $text .= "وضعیت: <b>{$this->cartReceiptStatusLabel($payment)}</b>";

        $this->updatePath('start');
        if ($this->callbackId) {
            $this->telegramSdk->answerCallback([
                'callback_query_id' => $this->callbackId,
                'text' => strip_tags($this->cartReceiptStatusLabel($payment)),
                'show_alert' => false,
                'cache_time' => 1,
            ]);
        }

        $this->method = 'toUser';

        return $this->sendMessage([
            'chat_id' => $this->chatId,
            'text' => headTitle('🧾 وضعیت رسید پرداخت').$text,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [[[
                    'text' => 'منو اصلی',
                    'callback_data' => 'type=home',
                    'style' => 'primary',
                ]]],
            ]),
        ], 'message');
    }

    protected function paymentCartBeCart($type)
    {
        $id = $type['id'] ?? null;
        $user = $this->user;
        $payment = Payment::where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (!$payment) {
            return $this->sendTemporaryMessage('❌ پرداخت پیدا نشد');
        }
        if ((string) $payment->status !== '0' || $this->cartReceiptWasSubmitted($payment)) {
            return $this->sendCartReceiptState($payment);
        }

        if ((int) $payment->type === 2) {
            $order = Orders::botManaged()->where('id', $payment->order_id)->where('user_id', $user->id)->first();
            if (!$order || !app(OrderLifecycleService::class)->canRenew($order)) {
                return $this->sendTemporaryMessage('❌ مهلت ۷ روزه تمدید این سفارش به پایان رسیده است.');
            }
        } elseif ((int) $payment->type === 3) {
            $order = Orders::botManaged()->where('id', $payment->order_id)->where('user_id', $user->id)->first();
            if (!$order || !app(OrderLifecycleService::class)->canBuyExtra($order)) {
                return $this->sendTemporaryMessage('خرید حجم برای این سفارش امکان‌پذیر نیست.');
            }
        }

        $this->updatePath('sendCartBeCartReceipt');
        $price = $payment->price;

        $cartBeCartRandom = Setting::where('key', 'cart_be_cart_random')->first();

        $isRandom = ($cartBeCartRandom && (int)$cartBeCartRandom->value === 1);

        $query = Carts::where('status', 1);

        if ($isRandom) {
            $cart = (clone $query)->inRandomOrder()->first();
        } else {
            $cart = (clone $query)
                ->where('is_default', 1)
                ->orderByDesc('id')
                ->first();
            if (!$cart) {
                $cart = (clone $query)->orderByDesc('id')->first();
            }
        }

        $cardNumber = $cart->cart ?? 'اطلاعات یافت نشد';
        $cardSheba = $cart->sheba ?? null;
        $cardName = $cart->name ?? '—';

        $paymentDetail = is_array($payment->detail) ? $payment->detail : [];
        $paymentDetail['cart-number'] = $cardNumber;
        $paymentDetail['cart-sheba'] = $cardSheba;
        $paymentDetail['cart-name'] = $cardName;
        $payment->method = 'cart-be-cart';
        $payment->detail = $paymentDetail;
        $payment->save();

        $tel_detail = is_array($user->tel_detail) ? $user->tel_detail : [];
        $tel_detail['payment-id'] = $payment->id;
        $tel_detail['payment-type'] = 'cart-be-cart';
        $tel_detail['payment-cart-number'] = $cardNumber;
        $tel_detail['payment-cart-sheba'] = $cardSheba;
        $tel_detail['payment-cart-name'] = $cardName;

        $user->tel_detail = $tel_detail;
        $user->save();

        $support = Setting::where('key', 'support_id')->first();


        $rialAmount = number_format($price * 10);
        $amount = number_format($price);
        $paymentRemark = $this->paymentOrderRemark($payment);
        $remarkText = $paymentRemark !== null
            ? "\n🏷 ریمارک سرویس: <code>" . $this->escapeHtml($paymentRemark) . "</code>"
            : '';
        $cardNumberLine = $this->cardNumberLine($cardNumber);
        $cardShebaLine = $this->cardShebaLine($cardSheba);
        $text = headTitle('💳 واریز مبلغ سفارش')."درخواست شما ثبت شد.
👝 مبلغ سفارش : <code>{$amount}</code> تومان
{$remarkText}
🔘 جهت تکمیل سفارش مبلغ فاکتور را به تومان به شماره کارت زیر واریز نموده و پس از واریز تصویر فیش را در همین مرحله برای ربات ارسال نمایید :

{$cardNumberLine}{$cardShebaLine}👤 به نام {$cardName}

در هنگام انتقال، از نوشتن توضیحات انتقال حاوی کلمات یا عبارات حساس مانند «وی‌پی‌ان vpn»، «کانفیگ»، «ویتوری»، «آی‌پی ثابت» و مشابه آن خودداری کنید
درصورت درج هر یک از این کلمات، حساب شما مسدود شده و کیف‌پول شارژ نخواهد شد

⚠️لطفا برای هربار انتقال به شماره کارت ها دقت کنید زیرا ممکن است تغییر کرده باشند
📸پس از واریز وجه، عکس رسید پرداختی خود را در همین قسمت ارسال کنید تا تراکنش شما بررسی و سپس در صورت صحت اطلاعات حساب کاربری تان شارژ شود
🚫تا قبل از ارسال رسید پرداختی از دکمه منو و یا بازگشت استفاده نکنید
⏳زمان بررسی تراکنش های کارت به کارت، بین 5 تا 30 دقیقه خواهد بود

توجه: لطفا از برنامه آپ برای انتقال استفاده نکنید، محدودیت داره

توجه: لطفا از برنامه آپ برای انتقال استفاده نکنید، محدودیت داره
چنانچه در پرداخت خود با مشکل مواجه شدید، به پشتیبانی مراجعه کنید :
📞 @{$support->value}";


        $buttons[] = [
            [
                'text' => '📤 ارسال رسید',
                'callback_data' => "type=paymentSendReceipt|id={$payment->id}"
            ]
        ];

        $buttons[] = [
            [
                'text' => 'منو اصلی',
                'callback_data' => "type=home",
                'style' => 'primary'
            ]
        ];

        return $this->sendMessage([
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons
            ])
        ], 'message');
    }

    protected function paymentSendReceipt($type)
    {
        $payment = Payment::where('id', (int) ($type['id'] ?? 0))
            ->where('user_id', $this->user->id)
            ->first();

        if (!$payment) {
            return $this->sendTemporaryMessage('❌ پرداخت پیدا نشد.');
        }

        if ((string) $payment->status !== '0' || $this->cartReceiptWasSubmitted($payment)) {
            return $this->sendCartReceiptState($payment);
        }

        $paymentDetail = is_array($payment->detail) ? $payment->detail : [];
        $telDetail = is_array($this->user->tel_detail) ? $this->user->tel_detail : [];
        $samePayment = (int) ($telDetail['payment-id'] ?? 0) === (int) $payment->id;
        $telDetail['payment-id'] = $payment->id;
        $telDetail['payment-type'] = 'cart-be-cart';
        $telDetail['payment-cart-number'] = $paymentDetail['cart-number']
            ?? ($samePayment ? ($telDetail['payment-cart-number'] ?? null) : null);
        $telDetail['payment-cart-sheba'] = $paymentDetail['cart-sheba']
            ?? ($samePayment ? ($telDetail['payment-cart-sheba'] ?? null) : null);
        $telDetail['payment-cart-name'] = $paymentDetail['cart-name']
            ?? ($samePayment ? ($telDetail['payment-cart-name'] ?? null) : null);
        $this->user->tel_detail = $telDetail;
        $this->user->save();

        $this->updatePath('sendCartBeCartReceipt');
        $text = headTitle('💳 پرداخت کارت به کارت');
        $text .= $this->escapeHtml(Setting::where('key', 'cart_be_cart_text')->value('value') ?: 'لطفا عکس رسید خود را ارسال کنید.');

        $buttons[] = [
            [
                'text' => 'منو اصلی',
                'callback_data' => "type=home",
                'style' => 'primary'
            ]
        ];

        return $this->sendMessage([
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons
            ])
        ], 'message');

    }

    protected function paymentSubmitCartBeCartReceipt()
    {
        $user = $this->user;
        $telDetail = is_array($user->tel_detail) ? $user->tel_detail : [];
        $paymentId = (int) ($telDetail['payment-id'] ?? 0);

        $payment = Payment::where('id', $paymentId)
            ->where('user_id', $user->id)
            ->first();
        if (!$payment) {
            return $this->sendTemporaryMessage('❌ تراکنش معتبر پیدا نشد.');
        }

        if ((string) $payment->status !== '0' || $this->cartReceiptWasSubmitted($payment)) {
            return $this->sendCartReceiptState($payment);
        }

        if (empty($this->messageId)) {
            return $this->sendTemporaryMessage('❌ پیام یا رسیدی ارسال نشده است.');
        }

        $channelId = null;
        $transactionChannel = Setting::where('key', 'cart_be_cart_id')->first();
        if (
            !is_null($transactionChannel) &&
            !empty($transactionChannel->value)
        ) {
            $channelId = $transactionChannel->value;
        } else {
            $admin = User::where('is_admin', 1)->first();
            if ($admin) {
                $channelId = $admin->tel_id;
            }
        }
        if (!$channelId) {
            return $this->sendTemporaryMessage('❌ مقصد ارسال رسید یافت نشد.');
        }

        if ($this->fileId == false) {
            $value = $this->text;
        } else {
            $fileId = $this->fileId;
            $fileName = 'telegram_' . time() . '_' . rand(1000, 9999) . '.jpg';
            $savePath = base_path('../public_html/uploads/telegram/' . $fileName);
            $download = $this->telegramSdk->downloadFileById($fileId, $savePath);
            if ($download['ok']) {
                $value = url('uploads/telegram/' . $fileName);
            }
        }
        if (!isset($value) || trim((string) $value) === '') {
            return $this->sendTemporaryMessage('❌ دریافت رسید ناموفق بود؛ لطفاً دوباره ارسال کنید.');
        }

        $reservationToken = (string) Str::uuid();
        $payment = DB::transaction(function () use ($paymentId, $user, $telDetail, $value, $reservationToken) {
            $lockedPayment = Payment::where('id', $paymentId)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if (
                !$lockedPayment
                || (string) $lockedPayment->status !== '0'
                || $this->cartReceiptWasSubmitted($lockedPayment)
            ) {
                return null;
            }

            $detail = is_array($lockedPayment->detail) ? $lockedPayment->detail : [];
            $detail['cart-number'] = $detail['cart-number']
                ?? ($telDetail['payment-cart-number'] ?? null);
            $detail['cart-sheba'] = $detail['cart-sheba']
                ?? ($telDetail['payment-cart-sheba'] ?? null);
            $detail['cart-name'] = $detail['cart-name']
                ?? ($telDetail['payment-cart-name'] ?? null);
            $detail['value'] = $value;
            $detail['receipt_is_photo'] = (bool) $this->fileId;
            $detail['receipt_details'] = app(PaymentReceiptFormatter::class)->snapshot($lockedPayment);
            $detail['receipt_submission_state'] = 'sending';
            $detail['receipt_submission_started_at'] = now()->toDateTimeString();
            $detail['receipt_submission_token'] = $reservationToken;

            $lockedPayment->method = 'cart-be-cart';
            $lockedPayment->detail = $detail;
            $lockedPayment->save();

            return $lockedPayment;
        });

        if (!$payment) {
            $currentPayment = Payment::where('id', $paymentId)
                ->where('user_id', $user->id)
                ->first();

            return $currentPayment
                ? $this->sendCartReceiptState($currentPayment)
                : $this->sendTemporaryMessage('❌ تراکنش معتبر پیدا نشد.');
        }

        $receiptParts = app(PaymentReceiptFormatter::class)->parts($payment, 'pending', $this->fileId ? 1024 : 4096);
        $caption = array_shift($receiptParts);

        $this->method = 'toUser';
        if ($this->fileId == false) {
            $sendResult = $this->sendMessage([
                'chat_id' => $channelId,
                'text' => $caption,
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [
                        [
                            [
                                'text' => '✅ تایید پرداخت',
                                'callback_data' => "type=adminConfirmCartReceipt|p_id={$payment->id}",
                                'style' => 'success'
                            ],
                            [
                                'text' => '❌ رد پرداخت',
                                'callback_data' => "type=adminRejectCartReceipt|p_id={$payment->id}",
                                'style' => 'danger'
                            ]
                        ]
                    ]
                ])
            ], 'message');
        } else {
            $sendResult = $this->telegramSdk->sendPhoto([
                'chat_id' => $channelId,
                'photo' => url($value),
                'caption' => $caption,
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [
                        [
                            [
                                'text' => '✅ تایید پرداخت',
                                'callback_data' => "type=adminConfirmCartReceipt|p_id={$payment->id}",
                                'style' => 'success'
                            ],
                            [
                                'text' => '❌ رد پرداخت',
                                'callback_data' => "type=adminRejectCartReceipt|p_id={$payment->id}",
                                'style' => 'danger'
                            ]
                        ]
                    ]
                ])
            ]);
        }

        if (empty($sendResult['ok'])) {
            DB::transaction(function () use ($payment, $reservationToken) {
                $lockedPayment = Payment::where('id', $payment->id)->lockForUpdate()->first();
                $detail = is_array($lockedPayment?->detail) ? $lockedPayment->detail : [];

                if (($detail['receipt_submission_token'] ?? null) !== $reservationToken) {
                    return;
                }

                unset(
                    $detail['value'],
                    $detail['receipt_submission_state'],
                    $detail['receipt_submission_started_at'],
                    $detail['receipt_submission_token']
                );
                $lockedPayment->detail = $detail;
                $lockedPayment->save();
            });

            return $this->sendTemporaryMessage('❌ ارسال رسید برای بررسی ناموفق بود؛ لطفاً دوباره تلاش کنید.');
        }

        DB::transaction(function () use ($payment, $reservationToken) {
            $lockedPayment = Payment::where('id', $payment->id)->lockForUpdate()->first();
            $detail = is_array($lockedPayment?->detail) ? $lockedPayment->detail : [];

            if (($detail['receipt_submission_token'] ?? null) !== $reservationToken) {
                return;
            }

            $detail['receipt_submission_state'] = 'submitted';
            $detail['receipt_submitted_at'] = now()->toDateTimeString();
            unset($detail['receipt_submission_started_at'], $detail['receipt_submission_token']);
            $lockedPayment->detail = $detail;
            $lockedPayment->save();
        });

        $this->sendReceiptContinuation($payment, $receiptParts, $channelId);

        $payment->refresh();
        $statusLabel = $this->cartReceiptStatusLabel($payment);

        return $this->sendMessage([
            'chat_id' => $this->chatId,
            'text' => headTitle('🧾 ثبت رسید پرداخت')."✅ رسید شما با موفقیت ارسال شد.\n\n🔢 شماره تراکنش: <code>{$payment->id}</code>\nوضعیت: <b>{$statusLabel}</b>",
            'parse_mode' => 'HTML',
        ], 'message');
    }

    protected function adminRejectCartReceipt($type)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $id = (int) ($type['p_id'] ?? 0);

        $payment = Payment::find($id);

        if (!$payment) {
            return $this->sendTemporaryMessage('❌ تراکنش یافت نشد.');
        }

        /*
        |--------------------------------------------------------------------------
        | Update Status
        |--------------------------------------------------------------------------
        */

        $alreadyRejected = false;
        $updated = Payment::where('id', $payment->id)
            ->where('status', 0)
            ->update([
                'status' => -1,
                'admin_id' => $this->user->id,
                'updated_at' => now(),
            ]);
        if ($updated !== 1) {
            $payment->refresh();
            if ((string) $payment->status === '-1') {
                $alreadyRejected = true;
            } else {
                if ($this->callbackId) {
                    return $this->telegramSdk->answerCallback([
                        'callback_query_id' => $this->callbackId,
                        'text' => 'این تراکنش قبلاً پردازش شده است: ' . strip_tags($this->cartReceiptStatusLabel($payment)),
                        'show_alert' => true,
                        'cache_time' => 1,
                    ]);
                }

                return $this->sendTemporaryMessage('این تراکنش قبلاً پردازش شده است.');
            }
        }
        $payment->refresh();

        if ($this->callbackId) {
            $this->telegramSdk->answerCallback([
                'callback_query_id' => $this->callbackId,
                'text' => $alreadyRejected
                    ? 'این تراکنش قبلاً رد شده بود؛ پیام به‌روزرسانی شد.'
                    : 'پرداخت رد و تراکنش لغو شد.',
                'show_alert' => false,
                'cache_time' => 1,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Channel ID
        |--------------------------------------------------------------------------
        */

        // Always edit the exact chat message whose button was pressed. The
        // configured receipt destination may have changed after it was sent.
        $channelId = $this->chatId;
        $support_id = Setting::where('key', 'support_id')->first();

        /*
        |--------------------------------------------------------------------------
        | Users
        |--------------------------------------------------------------------------
        */

        $targetUser = User::find($payment->user_id);

        if (!$targetUser) {
            return $this->sendTemporaryMessage('❌ کاربر تراکنش یافت نشد.');
        }

        /*
        |--------------------------------------------------------------------------
        | Payment Details
        |--------------------------------------------------------------------------
        */

        $price = number_format($payment->price);

        $this->sendAdminPaymentReceipt($payment, 'rejected', $channelId);

        if ($alreadyRejected) {
            return;
        }

        $userText = headTitle('❌ پرداخت شما تایید نشد');
        $userText .= "🔢 شماره تراکنش: <code>{$payment->id}</code>\n";
        $userText .= "💰 مبلغ: <code>{$price}</code> تومان\n\n";
        $userText .= "در صورت نیاز با پشتیبانی ارتباط بگیرید.";
        if (!is_null($support_id) && $support_id->value != 0) {
            $buttons[] = [
                [
                    'text' => 'پشتیبانی',
                    'url' => "https://t.me/$support_id->value",
                ]
            ];
        }
        $buttons[] = [
            [
                'text' => 'منو اصلی',
                'callback_data' => "type=home",
                'style' => 'primary'
            ]
        ];
        $this->method = 'toUser';
        return $this->sendMessage([
            'chat_id' => $targetUser->tel_id,
            'text' => $userText,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons
            ])
        ], 'message');
    }

    protected function adminConfirmCartReceipt($type)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $id = $type['p_id'];

        $payment = Payment::find($id);
        if (is_null($payment)) {
            return $this->sendTemporaryMessage('تراکنش یافت نشد');
        }

        if ((string) $payment->status === '1' && $this->canRetryPayment($payment)) {
            return $this->adminRetryPayment(['p_id' => $payment->id]);
        }

        if ((int) $payment->type === 2) {
            $order = Orders::botManaged()->where('id', $payment->order_id)
                ->where('user_id', $payment->user_id)
                ->first();
            if (!$order || !app(OrderLifecycleService::class)->canRenew($order)) {
                return $this->sendTemporaryMessage('❌ مهلت ۷ روزه تمدید این سفارش به پایان رسیده است؛ رسید تایید نشد.');
            }
        } elseif ((int) $payment->type === 3) {
            $order = Orders::botManaged()->where('id', $payment->order_id)
                ->where('user_id', $payment->user_id)
                ->first();
            if (!$order || !app(OrderLifecycleService::class)->canBuyExtra($order)) {
                return $this->sendTemporaryMessage('خرید حجم برای این سفارش امکان‌پذیر نیست؛ رسید تایید نشد.');
            }
        }

        if ((string) $payment->status === '0') {
            $updated = Payment::where('id', $payment->id)
                ->where('status', 0)
                ->update([
                    'status' => 1,
                    'admin_id' => $this->user->id,
                    'detail' => json_encode(array_merge($payment->detail ?? [], ['loyalty_approved_at' => ($payment->detail['loyalty_approved_at'] ?? now()->toIso8601String())])),
                    'updated_at' => now(),
                ]);
            if ($updated === 1) {
                return $this->finalPaymentStep($payment->fresh());
            }
        }

        return $this->sendTemporaryMessage('این تراکنش قبلاً پردازش شده است.');
    }

    protected function paymentWallet($type)
    {
        $id = $type['id'];
        $user = $this->user;
        $payment = Payment::where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (is_null($payment)) {
            return $this->sendTemporaryMessage('تراکنش یافت نشد');
        }

        if ((int) $payment->type === 2) {
            $order = Orders::botManaged()->where('id', $payment->order_id)
                ->where('user_id', $user->id)
                ->first();
            if (!$order || !app(OrderLifecycleService::class)->canRenew($order)) {
                return $this->sendTemporaryMessage('❌ مهلت ۷ روزه تمدید این سفارش به پایان رسیده است.');
            }
        } elseif ((int) $payment->type === 3) {
            $order = Orders::botManaged()->where('id', $payment->order_id)
                ->where('user_id', $user->id)
                ->first();
            if (!$order || !app(OrderLifecycleService::class)->canBuyExtra($order)) {
                return $this->sendTemporaryMessage('خرید حجم برای این سفارش امکان‌پذیر نیست.');
            }
        }
        $walletResult = DB::transaction(function () use ($payment, $user) {
            $lockedPayment = Payment::where('id', $payment->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();
            $lockedUser = User::where('id', $user->id)->lockForUpdate()->first();

            if (!$lockedPayment || !$lockedUser || (string) $lockedPayment->status !== '0') {
                return ['ok' => false, 'message' => 'این تراکنش قبلاً پردازش شده است.'];
            }
            if ((int) $lockedUser->balance < (int) $lockedPayment->price) {
                return ['ok' => false, 'insufficient' => true];
            }

            $before = (int) $lockedUser->balance;
            $lockedUser->balance = $before - (int) $lockedPayment->price;
            $lockedUser->save();

            $detail = is_array($lockedPayment->detail) ? $lockedPayment->detail : [];
            $detail['wallet_balance_before'] = $before;
            $detail['wallet_balance_after'] = (int) $lockedUser->balance;
            $lockedPayment->status = 1;
            $lockedPayment->method = 'wallet';
            $lockedPayment->detail = $detail;
            $lockedPayment->save();

            return ['ok' => true, 'payment' => $lockedPayment];
        });

        if (!empty($walletResult['insufficient'])) {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'موجودی شما برای پرداخت این سفارش کافی نیست.',
                'show_alert' => true,
                'cache_time' => 1,
            ];
            return $this->telegramSdk->answerCallback($data);
        }
        if (!($walletResult['ok'] ?? false)) {
            return $this->sendTemporaryMessage($walletResult['message'] ?? 'پرداخت انجام نشد.');
        }

        return $this->finalPaymentStep($walletResult['payment']);
    }

    private function canRetryPayment(Payment $payment): bool
    {
        return (string) $payment->status === '1'
            && in_array((string) $payment->type, ['1', '2', '3'], true)
            && in_array($payment->method, ['cart-be-cart', 'wallet'], true)
            && ($payment->detail['fulfillment']['status'] ?? '') !== 'completed';
    }

    private function retryPaymentKeyboard(Payment $payment): string
    {
        return json_encode(['inline_keyboard' => $this->canRetryPayment($payment) ? [[[
            'text' => '🔄 تلاش مجدد برای تحویل',
            'callback_data' => "type=adminRetryPayment|p_id={$payment->id}",
        ]]] : []]);
    }

    protected function adminRetryPayment($data)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $payment = Payment::find($data['p_id'] ?? null);
        if (!$payment || !$this->canRetryPayment($payment)) {
            return $this->sendTemporaryMessage('این تراکنش قابل اجرای مجدد نیست؛ ممکن است تکمیل یا برگشت داده شده باشد.');
        }
        if ((int) $payment->type === 1) {
            $preOrder = PreOrder::find($payment->order_id);
            $panelId = $preOrder?->data['pasarguard-id'] ?? 0;
            if (!$panelId && $preOrder) {
                $panelId = Inbounds::where('country_id', $preOrder->data['country-id'] ?? 0)->where('status', 1)->value('panel_id');
            }
        } else {
            $panelId = Orders::botManaged()->where('id', $payment->order_id)->where('user_id', $payment->user_id)->value('panel_id');
        }
        if (!$panelId || Panels::whereKey($panelId)->value('system_type') !== 'pasarguard') {
            return $this->sendTemporaryMessage('این گزینه برای سفارش‌های پاسارگارد است؛ اطلاعات پنل سفارش بررسی شود.');
        }

        // Old attempts have no saved target, so their remote outcome cannot be inferred safely.
        if (empty($payment->detail['fulfillment']['version']) && empty($data['legacy'])) {
            $text = headTitle('🔄 تلاش مجدد تحویل')."⚠️ تراکنش قدیمی #{$payment->id}\nاطلاعات تلاش قبلی ذخیره نشده است. ابتدا در پنل بررسی کنید که سرویس ساخته نشده یا تمدید/حجم اعمال نشده باشد.\nپس از بررسی، دکمهٔ زیر فقط عملیات باقی‌مانده را اجرا می‌کند؛ مبلغ دوباره کسر نمی‌شود.";
            $params = ['chat_id' => $this->chatId, 'message_id' => $this->messageId,
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [[[
                    'text' => 'پنل را بررسی کردم؛ تلاش مجدد',
                    'callback_data' => "type=adminRetryPayment|p_id={$payment->id}|legacy=1",
                ]]]])];
            return $this->isPhoto
                ? $this->telegramSdk->editCaption($params + ['caption' => $text])
                : $this->telegramSdk->editMessage($params + ['text' => $text]);
        }

        // A retry from the user's transaction list must not edit an unrelated channel message.
        if ($payment->method === 'cart-be-cart') {
            $receipt = $payment->detail['fulfillment']['receipt'] ?? null;
            $channelId = Setting::where('key', 'cart_be_cart_id')->value('value') ?: User::where('is_admin', 1)->value('tel_id');
            if ($receipt) {
                $this->chatId = $receipt['chat_id'];
                $this->messageId = $receipt['message_id'];
                $this->isPhoto = $receipt['is_photo'];
            } elseif ((string) $this->chatId !== (string) $channelId) {
                $notice = $this->telegramSdk->sendMessage(['chat_id' => $channelId, 'text' => headTitle('🔄 تلاش مجدد تحویل')."تراکنش #{$payment->id} در حال بررسی است.", 'parse_mode' => 'HTML']);
                if (empty($notice['ok'])) return $this->sendTemporaryMessage('ارسال پیام پیگیری به ادمین ناموفق بود.');
                $this->chatId = $channelId;
                $this->messageId = $notice['result']['message_id'];
                $this->isPhoto = false;
            }
        }
        return $this->finalPaymentStep($payment);
    }

    protected function finalPaymentStep($payment)
    {
        $lock = Cache::lock('bot-payment-fulfillment-'.$payment->id, 600);
        if (!$lock->get()) {
            return $this->telegramSdk->answerCallback(['callback_query_id' => $this->callbackId,
                'text' => 'این سفارش در حال پردازش است؛ کمی بعد دوباره بررسی کنید.', 'show_alert' => true]);
        }
        try {
            $payment->refresh();
            if ((string) $payment->status !== '1' || ($payment->detail['fulfillment']['status'] ?? '') === 'completed') return;
            $detail = $payment->detail ?? [];
            $detail['receipt_details'] = app(PaymentReceiptFormatter::class)->snapshot($payment);
            $state = $detail['fulfillment'] ?? [];
            $state['version'] = 1;
            $state['status'] = 'processing';
            $state['attempts'] = (int) ($state['attempts'] ?? 0) + 1;
            $state['started_at'] = now()->toIso8601String();
            if ($payment->method === 'cart-be-cart') {
                $state['receipt'] = [
                    'chat_id' => $this->chatId,
                    'message_id' => $this->messageId, 'is_photo' => $this->isPhoto,
                ];
            }
            $detail['fulfillment'] = $state;
            $payment->detail = $detail;
            $payment->save();
            $result = $this->executePaymentFulfillment($payment);
            if (!is_array($result) || ($result['status'] ?? null) !== false) {
                $payment->refresh();
                $detail = $payment->detail ?? [];
                $detail['fulfillment']['status'] = (int) $payment->status === -2 ? 'refunded' : 'completed';
                $detail['fulfillment']['completed_at'] = now()->toIso8601String();
                $payment->detail = $detail;
                $payment->save();
            }
            return $result;
        } finally {
            $lock->release();
        }
    }

    private function executePaymentFulfillment($payment)
    {
        try {
            $result = match ((string) $payment->type) {
                '1' => $this->submitOrder($payment->id),
                '2' => $this->clientFinalRenew(['id' => $payment->id]),
                '3' => $this->clientFinalExtra(['id' => $payment->id]),
                '4' => $this->addFundFinal(['id' => $payment->id]),
                default => ['status' => false, 'message' => 'Unknown payment type'],
            };
        } catch (\Throwable $exception) {
            Log::error('Bot payment fulfillment exception', [
                'payment_id' => $payment->id,
                'exception' => get_class($exception),
                'file' => basename($exception->getFile()),
                'line' => $exception->getLine(),
            ]);
            $result = ['status' => false, 'message' => 'Unexpected fulfillment error; check application log'];
        }

        if (is_array($result) && ($result['status'] ?? null) === false) {
            return $this->reportFulfillmentFailure($payment, $result);
        }

        return $result;
    }

    private function reportFulfillmentFailure(Payment $payment, array $failure)
    {
        // A failed response is not proof that a remote write failed. Keep the
        // approved payment and require reconciliation, rather than double-crediting it.
        $payment->refresh();
        if (!empty($failure['refund_safe'])) {
            $targetUser = User::find($payment->user_id);
            if ($targetUser) {
                $this->refundPaymentToWallet($payment, $targetUser, (int) $payment->type === 2 ? 'renew_failed' : 'extra_failed');
                $payment->refresh();
            }
        }
        $refunded = (int) $payment->status === -2;
        $detail = is_array($payment->detail) ? $payment->detail : [];
        $error = PasarGuard::errorMessage($failure);
        $detail['fulfillment'] = array_merge($detail['fulfillment'] ?? [], [
            'status' => $refunded ? 'refunded' : 'needs_review',
            'failed_at' => now()->toIso8601String(),
            'http_code' => $failure['http_code'] ?? $failure['response']['http_code'] ?? null,
            'remote_user_id' => $failure['user']['id'] ?? null,
            'message' => $error,
        ]);
        $payment->detail = $detail;
        $payment->save();
        Log::warning('Bot payment fulfillment needs review', [
            'payment_id' => $payment->id,
            'type' => $payment->type,
            'http_code' => $failure['http_code'] ?? null,
            'message' => $error,
        ]);

        $this->sendAdminPaymentReceipt($payment, $refunded ? 'refunded' : 'needs_review');
        $telId = User::whereKey($payment->user_id)->value('tel_id');
        if ($telId) {
            $this->telegramSdk->sendMessage([
                'chat_id' => $telId,
                'parse_mode' => 'HTML',
                'text' => headTitle($refunded ? '↩️ بازگشت مبلغ سفارش' : '⏳ پیگیری تحویل سفارش').($refunded
                    ? "❌ عملیات انجام نشد و مبلغ {$payment->price} تومان به کیف پول شما بازگردانده شد.\nشماره تراکنش: {$payment->id}"
                    : "⚠️ پرداخت شما ثبت شده، اما تکمیل سفارش نیاز به بررسی پشتیبانی دارد.\nشماره تراکنش: {$payment->id}\nلطفاً دوباره پرداخت نکنید."),
            ]);
        }

        return ['status' => false, 'payment_id' => $payment->id];
    }

    private function submitOrder($payment)
    {

        $payment = Payment::find($payment);
        $targetUser = User::find($payment->user_id);
        $adminMethod = 'toUser';
        $userMethod = 'toUser';

        $transactionChannel = Setting::where('key', 'cart_be_cart_id')->first();

        $channelId = (!is_null($transactionChannel) && !empty($transactionChannel->value))
            ? $transactionChannel->value
            : optional(User::where('is_admin', 1)->first())->tel_id;

        if (!$channelId) {
            return ['status' => false, 'message' => '❌ مقصد ارسال رسید یافت نشد.'];
        }

        if ($payment->method == 'cart-be-cart') {
            $adminMethod = 'edit';
            $this->sendAdminPaymentReceipt($payment, 'processing', $channelId);
        }
        if ($payment->method == 'wallet') {

            $caption = headTitle('✅ تأیید پرداخت و تحویل سفارش')."⏳ در حال پردازش سفارش هستیم...\nلطفاً چند لحظه صبر کنید.";

            $this->sendMessage([
                'chat_id' => $targetUser->tel_id,
                'text' => $caption,
                'parse_mode' => 'HTML',
            ], 'message');

            $userMethod = 'edit';
        }

        /*
        |--------------------------------------------------------------------------
        | Load Models
        |--------------------------------------------------------------------------
        */

        $preOrder = PreOrder::find($payment->order_id);
        $targetUser = User::find($payment->user_id);

        $orderDetail = $preOrder->data;

        $plan = Plans::find($orderDetail['plan-id'] ?? 0);
        if (!$plan) return ['status' => false, 'message' => 'تعرفه سفارش پیدا نشد؛ مدیر باید آن را بررسی کند.'];
        $catalog = app(\App\Services\BotCatalogService::class);
        $activeInbound = null;
        if ((int) ($orderDetail['pasarguard-id'] ?? 0) > 0) {
            $panel = Panels::where('system_type', 'pasarguard')->find($orderDetail['pasarguard-id']);
        } else {
            $activeInbound = $catalog->routes((int) $plan->type, (int) ($orderDetail['country-id'] ?? 0))->with('panel')->orderBy('id')->first();
            $panel = $activeInbound?->panel;
        }
        if (!$panel) return ['status' => false, 'message' => 'پنل یا اتصال سفارش در دسترس نیست؛ مدیر باید اتصال کشور را بررسی کند.'];
        $data['panel'] = $panel;
        $data['activeInbound'] = $activeInbound;
        $data['targetUser'] = $targetUser;
        $data['payment'] = $payment;
        $data['preOrder'] = $preOrder;
        $data['adminMethod'] = $adminMethod;
        $data['userMethod'] = $userMethod;
        $data['channelId'] = $channelId;
        $data['orderDetail'] = $orderDetail;
        $data['plan'] = $plan;

        return $this->generateAccount($data);
    }

    private function pasarGuardDeliveryOrder(Orders $order, Panels $panel): array
    {
        $sub = (string) $order->sub_id;
        if ($sub !== '' && !preg_match('#^https?://#i', $sub)) {
            $sub = rtrim($panel->sub_address ?: $panel->url, '/') . '/' . ltrim($sub, '/');
        }
        return ['order-id' => $order->id, 'code' => $order->detail['code'] ?? '', 'sub' => $sub, 'remark' => $order->remark];
    }

    private function generateAccount($data)
    {
        $panel = $data['panel'];
        $targetUser = $data['targetUser'];
        $payment = $data['payment'];
        $preOrder = $data['preOrder'];
        $adminMethod = $data['adminMethod'];
        $userMethod = $data['userMethod'];
        $channelId = $data['channelId'];
        $orderDetail = $data['orderDetail'];
        $plan = $data['plan'];

        $orderCountryId = (int) ($orderDetail['country-id'] ?? 0);
        $orderCountryName = $orderCountryId > 0
            ? Countries::whereKey($orderCountryId)->value('name')
            : ((int) ($orderDetail['pasarguard-id'] ?? 0) > 0 ? '🌍 همه کشورها' : null);

        if ($panel->system_type == 'pasarguard') {
            if (array_key_exists('pasarguard-id', $orderDetail) && $orderDetail['pasarguard-id'] != 0) {
                $activeGroup = Inbounds::where('panel_id', $panel->id)
                    ->where('status', 1)
                    ->pluck('inbound_id')
                    ->toArray();
                $inboundId = 0;
            } else {
                $activeGroup = Inbounds::where('panel_id', $panel->id)
                    ->where('country_id', $orderDetail['country-id'])
                    ->where('status', 1)
                    ->pluck('inbound_id')
                    ->toArray();
                $inboundId = $activeGroup[0] ?? 0;
            }

            $pasarGuard = new PasarGuard([
                'url' => $panel->url,
                'username' => $panel->username,
                'password' => $panel->password,
                'id' => $panel->id,
            ]);

            if (!$pasarGuard->checkConnection()) {
                return [
                    'status' => false,
                    'message' => $pasarGuard->getLoginStatus()['message'],
                ];
            }

            $existingOrders = Orders::where('user_id', $payment->user_id)
                ->where('detail->preOrderId', $preOrder->id)->orderBy('id')->get();
            $leftCount = max(0, (int) $preOrder->count - $existingOrders->count());
            $preOrder->update(['count_left' => $leftCount, 'status' => $leftCount === 0 ? 1 : 0]);
            $orders = $existingOrders->map(fn ($order) => $this->pasarGuardDeliveryOrder($order, $panel))->all();
            $failure = null;

            for ($i = 0; $i < $leftCount; $i++) {

                $remarkBase = $orderDetail['name'] !== 'random' ? $orderDetail['name'] : "{$targetUser->tel_id}";

                $item = $existingOrders->count() + $i + 1;
                $suffix = '_p'.$payment->id.'i'.$item;
                $prefix = trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $remarkBase), '-');
                $remark = substr($prefix ?: (string) $targetUser->tel_id, 0, 128 - strlen($suffix)) . $suffix;

                $bandwidth = (float)$plan->bandwidth;

                if ($extra = ExtraBandwidth::find($orderDetail['extra'] ?? null)) {
                    $bandwidth += (float)$extra->name;
                }


                $result = app(PasarGuardPaymentService::class)->createAccount($pasarGuard, $payment, $item, [
                    'username' => $remark,
                    'group_id' => $activeGroup,
                    'days' => (int)$plan->days,
                    'total_gb' => $bandwidth,
                    'client_type' => 'links',
                    'note' => 'Created from Telegram bot',
                    'status' => "on_hold",
                    "on_hold_timeout" => 0,
                    'on_hold_expire_duration' => (int)$plan->days * 24 * 60 * 60,
                    'auto_delete_in_days' => 7
                ], (int) $panel->id);

                if (!$result['status']) {
                    $failure = $result;
                    break;
                }

                $config = $result['config'];

                $Order = Orders::create([
                    'user_id' => $payment->user_id,
                    'remark' => $result['user']['username'] ?? $payment->fresh()->detail['fulfillment_operations']['create_'.$item]['params']['username'] ?? $remark,
                    'uid' => $result['user_id'],
                    'sub_id' => $result['subscription_url'] ?? '',
                    'plan' => $plan->id,
                    'panel_id' => $panel->id,
                    'inbound_id' => $inboundId,
                    'system_type' => 'pasarguard',
                    'expire_at' => null,
                    'status' => Orders::STATUS_ON_HOLD,
                    'detail' => [
                        'code' => $config,
                        'preOrderId' => $preOrder->id,
                        'is_all_countries' => !empty($orderDetail['pasarguard-id']),
                        'country-id' => $orderCountryId,
                        'country' => $orderCountryName,
                        'lifecycle' => ['provider_status' => Orders::STATUS_ON_HOLD],
                    ],
                ]);

                // Reuse the creation/retry response; an already-connected user may now be active.
                app(OrderLifecycleService::class)->applyPasarguardSnapshot($Order,
                    ($result['user'] ?? []) + ['status' => Orders::STATUS_ON_HOLD]);

                // Save each completed item before the next API request in a bulk order.
                $remaining = max(0, (int) $preOrder->count_left - 1);
                $preOrder->update(['count_left' => $remaining, 'status' => $remaining === 0 ? 1 : 0]);
                $orders[] = $this->pasarGuardDeliveryOrder($Order, $panel);
            }

            foreach ($orders as $singleOrder) {
                if ($singleOrder['code'] === '' || (!empty($orderDetail['pasarguard-id']) && $singleOrder['sub'] !== '')) {
                    $code = $singleOrder['sub'];
                    $codeText = "";
                } else {
                    $code = $singleOrder['code'];
                    $codeText = "🔑 کد کانفیگ:
<code>{$singleOrder['code']}</code>";
                }
                $photo = "https://api.qrserver.com/v1/create-qr-code/?size=500x500&data=" . urlencode($code);
                $photoParams = [
                    'chat_id' => $targetUser->tel_id,
                    'photo' => $photo,
                    'caption' => headTitle('✅ تحویل سفارش')."🧾 شماره سفارش:
<code>{$singleOrder['order-id']}</code>
$codeText
🔗 لینک ساب:
<code>{$singleOrder['sub']}</code>
",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=clientSingleOrder|id={$singleOrder['order-id']}",
                                ]
                            ]
                        ]
                    ]),
                ];
                $delivery = $this->telegramSdk->sendPhoto($photoParams);
                if (empty($delivery['ok'])) {
                    $textParams = $photoParams;
                    $textParams['text'] = $textParams['caption'];
                    unset($textParams['photo'], $textParams['caption']);
                    $delivery = $this->telegramSdk->sendMessage($textParams);
                }
                if (empty($delivery['ok'])) {
                    $failure ??= ['status' => false, 'message' => 'Service saved, but Telegram delivery failed'];
                }
            }
            if ($failure !== null) return $failure;

            $this->sendAdminPaymentReceipt($payment, 'approved', $channelId);

        } else {
            $session['session'] = "";
            if (!is_null($panel)) {
                $session = loginToSanaie([
                    'url' => $panel->url,
                    'username' => $panel->username,
                    'password' => $panel->password,
                ]);
            }

            if (empty($session['session'])) {

                $targetUser->increment('balance', $payment->price);

                $payment->update(['status' => -2]);
                $preOrder->update(['status' => -2]);

                $this->sendAdminPaymentReceipt($payment, 'refunded', $channelId);

                $this->method = $userMethod;
                return $this->sendMessage([
                    'chat_id' => $targetUser->tel_id,
                    'text' => headTitle('↩️ نتیجهٔ تحویل سفارش')."❌ عملیات تحویل سفارش انجام نشد.\n\n💰 مبلغ <code>{$payment->price}</code> تومان به کیف پول شما بازگردانده شد.",
                    'parse_mode' => 'HTML',
                ], 'message');
            }

            /*
            |--------------------------------------------------------------------------
            | Get Inbound
            |--------------------------------------------------------------------------
            */

            $activeInbound = $data['activeInbound'] ?? app(\App\Services\BotCatalogService::class)
                ->routes((int) $plan->type, $orderCountryId)->where('panel_id', $panel->id)->first();
            if (!$activeInbound) return ['status' => false, 'message' => 'اینباند فعال برای کشور سفارش پیدا نشد.'];

            $inbound = json_decode($activeInbound->setting, true);
            if (!$inbound) {
                return $this->sendTemporaryMessage('❌ اینباند یافت نشد.');
            }


            $inbound['settings'] = json_decode($inbound['settings'] ?? '{}', true);
            $inbound['streamSettings'] = json_decode($inbound['streamSettings'] ?? '{}', true);
            $inbound['sniffing'] = json_decode($inbound['sniffing'] ?? '{}', true);
            /*
            |--------------------------------------------------------------------------
            | Create Clients
            |--------------------------------------------------------------------------
            */

            $leftCount = (int)$preOrder->count_left;
            $successCount = 0;
            $orders = [];

            $address = $session['raw']['Domain'] ?? null;

            for ($i = 0; $i < $leftCount; $i++) {

                $remarkBase = $orderDetail['name'] === 'random'
                    ? ($targetUser->username ?? 'user')
                    : $orderDetail['name'];

                $remark = $remarkBase . '-' . rand(1111, 9999);

                $bandwidth = (float)$plan->bandwidth;

                if ($extra = ExtraBandwidth::find($orderDetail['extra'] ?? null)) {
                    $bandwidth += (float)$extra->name;
                }

                $expireTime = Carbon::now()
                        ->addDays((int)$plan->days)
                        ->timestamp * 1000;

                $addClientData = [
                    'serverUrl' => $panel->url,
                    'sessionCookie' => $session['session'],
                    'inboundId' => $inbound['id'],
                    'email' => $remark,
                    'uuid' => (string)Str::uuid(),
                    'subId' => Str::random(16),
                    'expiryTimestamp' => $expireTime,
                    'limitIp' => 0,
                    'totalGB' => gbToByte($bandwidth),
                ];
                $addClient = addClient($addClientData);

                if (!($addClient['success'] ?? false)) {
                    continue;
                }

                $code = makeSanaeiVlessConfig($inbound['streamSettings'], $addClientData['uuid'], $remark);

                $Order = Orders::create([
                    'user_id' => $payment->user_id,
                    'remark' => $remark,
                    'uid' => $addClientData['uuid'],
                    'sub_id' => $addClientData['subId'],
                    'plan' => $plan->id,
                    'panel_id' => $panel->id,
                    'system_type' => 'sanaie',
                    'inbound_id' => $activeInbound->id,
                    'status' => 1,
                    'expire_at' => Carbon::now()->addDays($plan->days)->format('Y-m-d H:i:s'),
                    'detail' => [
                        'code' => $code,
                        'preOrderId' => $preOrder->id,
                        'is_all_countries' => !empty($orderDetail['pasarguard-id']),
                        'country-id' => $orderCountryId,
                        'country' => $orderCountryName,
                    ],
                ]);

                $orders[] = [
                    'order-id' => $Order->id,
                    'code' => $code,
                    'sub' => "{$panel->sub_address}/sub/{$Order->sub_id}",
                    'remark' => $Order->remark,
                ];
                $successCount++;
            }

            /*
            |--------------------------------------------------------------------------
            | Update PreOrder
            |--------------------------------------------------------------------------
            */

            $preOrder->update([
                'status' => $successCount == $preOrder->count ? 1 : 0,
                'count_left' => max(0, $preOrder->count_left - $successCount),
            ]);

            /*
            |--------------------------------------------------------------------------
            | Send Orders to User
            |--------------------------------------------------------------------------
            */

            foreach ($orders as $singleOrder) {
                $photo = "https://api.qrserver.com/v1/create-qr-code/?size=500x500&data=" . urlencode($singleOrder['code']);
                $this->telegramSdk->sendPhoto([
                    'chat_id' => $targetUser->tel_id,
                    'photo' => $photo,
                    'caption' => headTitle('✅ تحویل سفارش')."🧾 شماره سفارش:
<code>{$singleOrder['order-id']}</code>

🔑 کد کانفیگ:
<code>{$singleOrder['code']}</code>

🔗 لینک ساب:
<code>{$singleOrder['sub']}</code>
",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=clientSingleOrder|id={$singleOrder['order-id']}",
                                ]
                            ]
                        ]
                    ]),
                ]);
            }

            /*
            |--------------------------------------------------------------------------
            | Final Report
            |--------------------------------------------------------------------------
            */

            $this->sendAdminPaymentReceipt($payment, 'approved', $channelId);
        }
    }

    protected function clientOrders($data)
    {
        $page = $data['page'] ?? 1;
        $status = $data['status'] ?? 'all';
        $search = $data['search'] ?? null;

        $user = $this->user;
        if ($this->callbackId) {
            $this->telegramSdk->answerCallback([
                'callback_query_id' => $this->callbackId,
                'text' => 'در حال به‌روزرسانی وضعیت سفارش‌ها…',
                'show_alert' => false,
                'cache_time' => 0,
            ]);
        }

        $lifecycle = app(OrderLifecycleService::class);
        $lifecycle->refreshPasarguardListStatuses($user->id);

        $query = Orders::botManaged()->where('user_id', $user->id);

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        if (!empty($search)) {
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('remark', 'like', "%{$search}%")
                    ->orWhere('detail->code', $search);
            });
        }

        $list = $lifecycle->orderByStatus($query)
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'page', $page);

        /*
        |--------------------------------------------------------------------------
        | Text
        |--------------------------------------------------------------------------
        */

        $text = headTitle("📦 لیست سفارش‌ها");

        if ($list->count() == 0) {
            $text .= "❌ موردی یافت نشد.";
        } else {
            $text .= "🟢 فعال | 🟣 در انتظار اتصال\n🟠 حجم تمام\n";
            $text .= "🔵 زمان تمام | 🔴 لغو/غیرفعال\n\n";
            $text .= "برای مشاهده جزئیات روی سفارش کلیک کنید 👇\n\n";
        }

        /*
        |--------------------------------------------------------------------------
        | Buttons (Orders list)
        |--------------------------------------------------------------------------
        */

        $keyboard = ['inline_keyboard' => []];

        if ($list->count() > 0) {
            $orderCountries = app(OrderCountryResolver::class)->resolve($list->getCollection());

            foreach ($list as $order) {
                $country = $orderCountries[$order->id] ?? '🌍 نامشخص';
                $status = $lifecycle->statusMeta($order);
                $keyboard['inline_keyboard'][] = [
                    [
                        'text' => "{$status['icon']} {$order->id} | {$country}",
                        'callback_data' => "type=clientSingleOrder|id={$order->id}"
                    ]
                ];
            }

        }

        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        $pagination = $this->paginationFooterButton($list, $page, 'clientOrders');
        if (!empty($pagination)) {
            $keyboard['inline_keyboard'][] = $pagination;
        }

        $keyboard['inline_keyboard'][] = [['text' => 'منو', 'callback_data' => 'type=home']];

        /*
        |--------------------------------------------------------------------------
        | Send message
        |--------------------------------------------------------------------------
        */
        $data = [
            'chat_id' => $this->chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode($keyboard)
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function clientSingleOrder($data)
    {
        $id = $data['id'] ?? null;
        $user = $this->user;

        if ($this->callbackId) {
            $this->telegramSdk->answerCallback([
                'callback_query_id' => $this->callbackId,
                'text' => 'در حال دریافت جزئیات سفارش…',
                'show_alert' => false,
                'cache_time' => 0,
            ]);
        }

        if (!$id) {
            return $this->telegramSdk->sendMessage([
                'chat_id' => $user->tel_id,
                'text' => headTitle('❌ بررسی سفارش')."سفارش نامعتبر است.\nلطفا دوباره از بخش «سرویس های من» سفارش خود را انتخاب کنید.",
                'parse_mode' => 'HTML',
            ]);
        }

        $order = Orders::botManaged()->where('id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (is_null($order)) {
            return $this->telegramSdk->sendMessage([
                'chat_id' => $user->tel_id,
                'text' => headTitle('🚫 بررسی سفارش')."سفارش یافت نشد.\nاین سفارش وجود ندارد یا متعلق به حساب شما نیست.",
                'parse_mode' => 'HTML',
            ]);
        }

        $panel = Panels::find($order->panel_id);

        if (is_null($panel)) {
            return $this->telegramSdk->sendMessage([
                'chat_id' => $user->tel_id,
                'text' => headTitle('⚠️ دریافت اطلاعات سرویس')."پنل مربوط به این سفارش پیدا نشد. لطفا با پشتیبانی در ارتباط باشید.",
                'parse_mode' => 'HTML',
            ]);
        }

        $lifecycle = app(OrderLifecycleService::class);
        $lifecycle->refreshTimeStatus($order);

        if ($lifecycle->shouldSkipProviderRefresh($order)) {
            $configDetail = ['status' => false, 'skipped_cancelled' => true];
        } else {
            try {
                $configDetail = getConfigDetail($order);
            } catch (\Throwable $exception) {
                Log::warning('Could not load live order details', [
                    'order_id' => $order->id,
                    'message' => $exception->getMessage(),
                ]);
                $configDetail = ['status' => false];
            }
        }

        if ($configDetail['status'] ?? false) {
            $lifecycle->applyConfigDetail($order, $configDetail);
            $order = $order->fresh();
        }

        $detail = is_array($order->detail)
            ? $order->detail
            : (json_decode($order->detail, true) ?: []);
        $canRenew = $lifecycle->canRenew($order);
        $status = $lifecycle->statusMeta($order);

        $buttons = [];

        $allowSellExtra = Setting::where('key', 'extra')->value('value') == 1;

        if ($panel->system_type != 'pasarguard' && $status['key'] !== Orders::STATUS_INACTIVE) {
            $buttons[] = [
                [
                    'text' => '✏️ تغییر نام',
                    'callback_data' => "type=clientChangeConfigName|id={$order->id}",
                ],
                [
                    'text' => '🔗 تغییر کد',
                    'callback_data' => "type=clientChangeConfigUid|id={$order->id}",
                ],
            ];
        }


        if ($allowSellExtra && in_array($status['key'], [Orders::STATUS_ACTIVE, Orders::STATUS_DATA_EXHAUSTED], true)) {
            $buttons[] = [
                [
                    'text' => '➕ خرید حجم',
                    'callback_data' => "type=clientBuyExtra|id={$order->id}",
                ],
                ...($canRenew ? [[
                    'text' => '🔄 تمدید سرویس',
                    'callback_data' => "type=clientRenewOrder|id={$order->id}",
                ]] : []),
            ];

        } else {
            $row = [];
            if ($canRenew) {
                $row[] = [
                    'text' => '🔄 تمدید سرویس',
                    'callback_data' => "type=clientRenewOrder|id={$order->id}",
                ];
            }
            if ($row !== []) {
                $buttons[] = $row;
            }
        }

        $buttons[] = [
            [
                'text' => '📚 راهنمای اتصال',
                'url' => 'https://t.me/ipsabetme/118',
            ],
            [
                'text' => '📋 لیست تراکنش‌ها',
                'callback_data' => "type=clientOrderTransactions|id={$order->id}|action=delete",
            ],
        ];

        $buttons[] = [

            [
                'text' => '🏠 منو اصلی',
                'callback_data' => 'type=home|action=delete',
            ],
            [
                'text' => '🔙 بازگشت',
                'callback_data' => 'type=clientOrders|action=delete',
            ],

        ];


        $expireTime = $lifecycle->expiryLabel($order);

        $warning = '';
        if ($configDetail['status'] ?? false) {
            $totalGb = $configDetail['data']['totalGb'];
            $totalUsed = $configDetail['data']['totalUsed'];
            $left = $configDetail['data']['left'];
            $code = $configDetail['data']['code'];
        } else {
            $cached = is_array($detail['lifecycle'] ?? null) ? $detail['lifecycle'] : [];
            $totalGb = $cached['total_gb'] ?? 'نامشخص';
            $totalUsed = $cached['used_gb'] ?? 'نامشخص';
            $left = $cached['left_gb'] ?? 'نامشخص';
            $code = $detail['code'] ?? null;
            $warning = !empty($configDetail['skipped_cancelled'])
                ? "\nℹ️ <i>سفارش غیرفعال است؛ اطلاعات ذخیره‌شده نمایش داده شد.</i>\n"
                : "\n⚠️ <i>اطلاعات لحظه‌ای پنل در دسترس نیست.</i>\n";
        }

        if ($status['key'] === Orders::STATUS_INACTIVE) {
            foreach ($buttons as $rowIndex => $row) {
                $buttons[$rowIndex] = array_values(array_filter($row, function (array $button) {
                    $callback = $button['callback_data'] ?? '';

                    return !str_contains($callback, 'type=clientRenewOrder')
                        && !str_contains($callback, 'type=clientBuyExtra');
                }));
            }
            $buttons = array_values(array_filter($buttons));
        }

        $configCodeRaw = $code ?? '-';

        $subId = (string) $order->sub_id;
        $subUrl = preg_match('#^https?://#i', $subId)
            ? $subId
            : rtrim((string) $panel->sub_address, '/') . '/' . ltrim($subId, '/');

        $subUrlSafe = htmlspecialchars($subUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $message = headTitle("📄 جزئیات سفارش #{$order->id}");
        $countryLabel = app(OrderCountryResolver::class)->resolve([$order])[$order->id];
        $message .= '<b>کشور:</b> '.htmlspecialchars($countryLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."\n";
        $message .= "<b>وضعیت:</b> {$status['icon']} {$status['label']}\n";
        $message .= "<b>حجم کل:</b> {$totalGb} گیگ\n";
        $message .= "<b>حجم مصرف شده:</b> {$totalUsed} گیگ\n";
        $message .= "<b>حجم باقی مانده:</b> {$left} گیگ\n";
        $message .= "<b>زمان پایان:</b> {$expireTime}\n\n";
        $message .= $warning;
        if ($order->inbound_id != 0) {
            $configCode = htmlspecialchars($configCodeRaw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $message .= "<b>کد کانفیگ:</b>\n<code>{$configCode}</code>\n\n";
        } else {
            $code = $subUrl;
        }
        $message .= "<b>لینک ساب:</b>\n<code>{$subUrlSafe}</code>";

        /*
         * نکته مهم:
         * caption در sendPhoto محدودیت دارد.
         * اگر متن طولانی شد، اول QR را می فرستیم، بعد متن کامل را با sendMessage ارسال می کنیم.
         */
        $qrValue = $code ?: $subUrl;
        $photo = "https://api.qrserver.com/v1/create-qr-code/?size=500x500&data=" . urlencode($qrValue);

        $replyMarkup = json_encode(['inline_keyboard' => $buttons]);
        $shortCaption = mb_strlen(strip_tags($message), 'UTF-8') <= 900;
        $photoParams = [
            'chat_id' => $user->tel_id,
            'photo' => $photo,
            'caption' => $shortCaption ? $message : headTitle("📄 جزئیات سفارش #{$order->id}"),
            'parse_mode' => 'HTML',
        ];
        if ($shortCaption) {
            $photoParams['reply_markup'] = $replyMarkup;
        }
        $photoResult = $this->telegramSdk->sendPhoto($photoParams);

        if (!empty($photoResult['ok']) && $shortCaption) {
            $this->deleteChat();

            return $photoResult;
        }

        if (empty($photoResult['ok'])) {
            Log::warning('Telegram could not send order QR; falling back to text', [
                'order_id' => $order->id,
                'telegram_response' => $photoResult,
            ]);
        }

        $messageResult = $this->telegramSdk->sendMessage([
            'chat_id' => $user->tel_id,
            'text' => $message,
            'parse_mode' => 'HTML',
            'reply_markup' => $replyMarkup,
        ]);

        if (!empty($messageResult['ok'])) {
            $this->deleteChat();
        }

        return $messageResult;
    }

    protected function clientOrderTransactions($data)
    {
        $order = Orders::botManaged()->where('id', $data['id'] ?? null)
            ->where('user_id', $this->user->id)
            ->first();
        if (!$order) {
            return $this->sendTemporaryMessage('سفارش مورد نظر یافت نشد.');
        }

        $page = max(1, (int) ($data['page'] ?? 1));
        $payments = $this->orderTransactionsQuery($order)
            ->orderByDesc('id')
            ->paginate(8, ['*'], 'page', $page);
        $remark = $this->escapeHtml($order->remark);

        return $this->sendTransactionsPage(
            $payments,
            "📋 تراکنش‌های سفارش #{$order->id}\n🏷 {$remark}",
            "clientOrderTransactions|id={$order->id}",
            "type=clientSingleOrder|id={$order->id}|action=delete"
        );
    }

    protected function clientWalletTransactions($data)
    {
        $page = max(1, (int) ($data['page'] ?? 1));
        $payments = $this->walletTransactionsQuery($this->user)
            ->orderByDesc('id')
            ->paginate(8, ['*'], 'page', $page);

        return $this->sendTransactionsPage(
            $payments,
            '💰 تراکنش‌های کیف پول' . "\nموجودی: " . number_format((float) $this->user->balance) . ' تومان',
            'clientWalletTransactions',
            'type=addFund',
            false,
            true
        );
    }

    protected function adminOrderTransactions($data)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $order = Orders::botManaged()->find($data['id'] ?? null);
        if (!$order) {
            return $this->sendTemporaryMessage('سفارش مورد نظر یافت نشد.');
        }

        $page = max(1, (int) ($data['page'] ?? 1));
        $payments = $this->orderTransactionsQuery($order)
            ->orderByDesc('id')
            ->paginate(5, ['*'], 'page', $page);
        $remark = $this->escapeHtml($order->remark);
        $owner = User::find($order->user_id);
        $ownerLabel = $owner
            ? ($owner->username ? '@' . ltrim($owner->username, '@') : ($owner->first_name ?: $owner->tel_id))
            : 'کاربر نامشخص';
        $ownerInfo = $this->escapeHtml($ownerLabel)
            . ($owner ? ' | ' . $this->escapeHtml($owner->tel_id) : '');

        return $this->sendTransactionsPage(
            $payments,
            "📋 تراکنش‌های کامل سفارش #{$order->id}\n🏷 {$remark}\n👤 {$ownerInfo}",
            "adminOrderTransactions|id={$order->id}",
            "type=adminOrderSingle|id={$order->id}",
            true
        );
    }

    protected function adminUserPayments($data)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $userId = (int) ($data['id'] ?? 0);
        $payments = Payment::where('user_id', $userId)->orderByDesc('id')
            ->paginate(5, ['*'], 'page', max(1, (int) ($data['page'] ?? 1)));
        return $this->sendTransactionsPage($payments, '📋 همه تراکنش‌ها و پیگیری تحویل',
            "adminUserPayments|id={$userId}", "type=adminUserDetail|id={$userId}", true);
    }

    protected function adminWalletTransactions($data)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $targetUser = User::find($data['id'] ?? null);
        if (!$targetUser) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد.');
        }

        $page = max(1, (int) ($data['page'] ?? 1));
        $payments = $this->walletTransactionsQuery($targetUser)
            ->orderByDesc('id')
            ->paginate(5, ['*'], 'page', $page);
        $userLabel = $targetUser->username
            ? '@' . ltrim($targetUser->username, '@')
            : ($targetUser->first_name ?: $targetUser->tel_id);

        return $this->sendTransactionsPage(
            $payments,
            '💰 تراکنش‌های کیف پول ' . $this->escapeHtml($userLabel)
                . "\nموجودی: " . number_format((float) $targetUser->balance) . ' تومان',
            "adminWalletTransactions|id={$targetUser->id}",
            "type=adminUserBalance|id={$targetUser->id}",
            true,
            true
        );
    }

    protected function clientChangeConfigName($data)
    {
        $orderId = $data['id'];
        $user = $this->user;

        $orderQuery = Orders::botManaged()->where('id', $orderId);
        if (!$this->isAdmin) {
            $orderQuery->where('user_id', $user->id);
        }
        $order = $orderQuery->first();
        if (!$order) {
            return $this->sendTemporaryMessage('سفارش مورد نظر یافت نشد.');
        }
        $panel = Panels::find($order->panel_id);
        if (!$panel) {
            return $this->sendTemporaryMessage('پنل مربوط به سفارش یافت نشد.');
        }

        if ($panel->system_type == 'pasarguard') {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'امکان تغییر نام وجود ندارد',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            return $this->telegramSdk->answerCallback($data);
        }
        $this->updatePath('clientChangeConfigNameSubmit');
        $this->deleteChat();

        $telDetail = $user->tel_detail ?? [];
        $telDetail['order-id'] = $orderId;
        $user->tel_detail = $telDetail;
        $user->save();

        $text = headTitle('✏️ تغییر نام کانفیگ');
        $text .= " مقدار قبلی : <b>" . $this->escapeHtml($order->remark) . "</b>\n\n";

        $buttons = [];

        $buttons[] = $this->clientFooterButtons("type=clientSingleOrder|id={$order->id}");


        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function clientChangeConfigNameSubmit($data)
    {
        $name = $data['name'];
        if (!preg_match('/^[a-zA-Z]+$/', $name)) {
            return $this->sendTemporaryMessage(
                '❌ نام فقط باید شامل حروف انگلیسی باشد.'
            );
        }

        $name = $name . '-' . rand(100, 999);

        $user = $this->user;
        $userDetail = $user->tel_detail;

        $orderQuery = Orders::botManaged()->where('id', $userDetail['order-id'] ?? null);
        if (!$this->isAdmin) {
            $orderQuery->where('user_id', $user->id);
        }
        $order = $orderQuery->first();
        if (!$order) {
            return $this->sendTemporaryMessage('سفارش مورد نظر یافت نشد.');
        }

        $panel = Panels::find($order->panel_id);
        $inbound = Inbounds::find($order->inbound_id);
        if (!$panel || !$inbound || $panel->system_type == 'pasarguard') {
            return $this->sendTemporaryMessage('اطلاعات پنل سفارش کامل نیست یا امکان تغییر نام وجود ندارد.');
        }
        $loginData = [
            'username' => $panel->username,
            'password' => $panel->password,
            'url' => $panel->url,
        ];
        $session = loginToSanaie($loginData);

        $clientRequestData = [
            'sessionCookie' => $session['session'],
            'serverUrl' => $panel->url,
            'uuid' => $order->uid,
        ];

        $clientData = getClient($clientRequestData)['obj'][0];
        $result = [
            'serverUrl' => $panel->url,
            'sessionCookie' => $session['session'],
            'inboundId' => $clientData['inboundId'],
            'oldUuid' => $order->uid,
            'uuid' => $order->uid,
            'email' => $name,
            'expiryTimestamp' => $clientData['expiryTime'],
            'limitIp' => 0,
            'subId' => $clientData['subId'],
            'totalGB' => $clientData['total'],
        ];

        $result = updateClient($result);
        if ($result['success']) {

            $code = makeSanaeiVlessConfig(json_decode($inbound->setting, true)['streamSettings'], $order->uid, $name);

            $orderDetail = $order->detail;
            $orderDetail['code'] = $code;

            $order->remark = $name;
            $order->detail = $orderDetail;
            $order->save();
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'نام کانفیگ با موفقیت تغییر پیدا کرد.',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            $this->telegramSdk->answerCallback($data);

            $data['id'] = $order->id;
            return $this->clientSingleOrder($data);
        } else {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'خطا در تغییر نام کانفیگ',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            $this->telegramSdk->answerCallback($data);

            $data['id'] = $order->id;
            return $this->clientSingleOrder($data);
        }

    }

    protected function clientChangeConfigUid($data)
    {
        $id = $data['id'];
        $uid = (string)Str::uuid();

        $orderQuery = Orders::botManaged()->where('id', $id);
        if (!$this->isAdmin) {
            $orderQuery->where('user_id', $this->user->id);
        }
        $order = $orderQuery->first();
        if (!$order) {
            return $this->sendTemporaryMessage('سفارش مورد نظر یافت نشد.');
        }
        $panel = Panels::find($order->panel_id);
        if (!$panel) {
            return $this->sendTemporaryMessage('پنل مربوط به سفارش یافت نشد.');
        }
        if ($panel->system_type == 'pasarguard') {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'امکان تغییر کد وجود ندارد',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            return $this->telegramSdk->answerCallback($data);
        }

        $name = $order->remark;

        $panel = Panels::find($order->panel_id);
        $inbound = Inbounds::find($order->inbound_id);
        $loginData = [
            'username' => $panel->username,
            'password' => $panel->password,
            'url' => $panel->url,
        ];
        $session = loginToSanaie($loginData);
        $clientRequestData = [
            'sessionCookie' => $session['session'],
            'serverUrl' => $panel->url,
            'uuid' => $order->uid,
        ];
        $clientData = getClient($clientRequestData)['obj'][0];

        $result = [
            'serverUrl' => $panel->url,
            'sessionCookie' => $session['session'],
            'inboundId' => $clientData['inboundId'],
            'oldUuid' => $order->uid,
            'uuid' => $uid,
            'email' => $name,
            'expiryTimestamp' => $clientData['expiryTime'],
            'limitIp' => 0,
            'subId' => $clientData['subId'],
            'totalGB' => $clientData['total'],
        ];

        $result = updateClient($result);
        if ($result['success']) {

            $code = makeSanaeiVlessConfig(json_decode($inbound->setting, true)['streamSettings'], $uid, $name);

            $orderDetail = $order->detail;
            $orderDetail['code'] = $code;

            $order->uid = $uid;
            $order->detail = $orderDetail;
            $order->save();
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'کد کانفیگ با موفقیت تغییر پیدا کرد.',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            $this->telegramSdk->answerCallback($data);

            $data['id'] = $order->id;
            $this->deleteChat();
            return $this->clientSingleOrder($data);
        } else {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'خطا در تغییر کد کانفیگ',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            $this->telegramSdk->answerCallback($data);

            $data['id'] = $order->id;
            return $this->clientSingleOrder($data);
        }

    }

    protected function clientRenewOrder($data)
    {
        if (!app(\App\Services\BotCatalogService::class)->enabled('renew')) return $this->purchaseError('این قابلیت فعلاً از سمت مدیریت غیرفعال است.');

        $orderId = $data['id'] ?? null;
        $order = Orders::botManaged()->where('id', $orderId)
            ->where('user_id', $this->user->id)
            ->first();

        if (!$order) {
            return $this->sendTemporaryMessage('سفارش مورد نظر یافت نشد.');
        }

        if (!app(OrderLifecycleService::class)->canRenew($order)) {
            return $this->sendTemporaryMessage('❌ مهلت ۷ روزه تمدید این سفارش به پایان رسیده است.');
        }

        $panel = Panels::find($order->panel_id);

        if (!$panel) {
            return $this->sendTemporaryMessage('پنل مربوط به سفارش یافت نشد.');
        }

        $plans = Plans::where('type', $panel->panel_type)->where('status', 1)->whereNull('deleted_at')->orderby('id')->get();

        if (count($plans) > 0) {
            $pricing = app(OrderPricingService::class);
            $pricingPanel = $pricing->isAllCountries($order, $panel) ? $panel : null;

            foreach ($plans as $item) {

                $planPrice = $pricing->amount((float) $item->price, (float) $item->discount, $pricingPanel);
                $name = !is_null($item->name) ? $item->name : 'بدون نام';
                try {
                    $price = number_format(app(CustomerLoyaltyService::class)->quote($this->user, (int) $panel->panel_type, $planPrice)['amount']);
                } catch (\RuntimeException $e) {
                    return $this->sendTemporaryMessage($e->getMessage());
                }
                $keyboard[] = [

                    [
                        'text' => "{$name} | مبلغ:$price T",
                        'callback_data' => "type=clientSubmitRenew|o_id={$order->id}|pl_id={$item->id}",
                    ],
                ];
            }
        }
        $text = headTitle('تمدید سرویس');
        $remark = $this->escapeHtml($order->remark);
        $text .= "🏷 <b>ریمارک سرویس:</b> <code>{$remark}</code>\n\n";
        $text .= "💡 لطفاً یکی از تعرفه‌های زیر را انتخاب کنید:";

        $keyboard[] = $this->clientFooterButtons("type=clientSingleOrder|id={$order->id}");
        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];
        $this->deleteChat();
        $this->method = 'toUser';
        return $this->sendMessage($data, 'message');

    }

    protected function clientSubmitRenew($data)
    {
        if (!app(\App\Services\BotCatalogService::class)->enabled('renew')) return $this->purchaseError('این قابلیت فعلاً از سمت مدیریت غیرفعال است.');


        $orderId = $data['o_id'];
        $planId = $data['pl_id'];
        $user = $this->user;
        $order = Orders::botManaged()->where('id', $orderId)
            ->where('user_id', $user->id)
            ->first();
        $plan = Plans::where('status', 1)->whereNull('deleted_at')->find($planId);

        if (!$order || !$plan) {
            return $this->sendTemporaryMessage('سفارش یا تعرفه مورد نظر یافت نشد.');
        }

        if (!app(OrderLifecycleService::class)->canRenew($order)) {
            return $this->sendTemporaryMessage('❌ مهلت ۷ روزه تمدید این سفارش به پایان رسیده است.');
        }

        $panel = Panels::find($order->panel_id);

        if (!$panel) {
            return $this->sendTemporaryMessage('پنل مربوط به سفارش یافت نشد.');
        }
        if ((string) $plan->type !== (string) $panel->panel_type) {
            return $this->sendTemporaryMessage('تعرفه انتخاب‌شده مربوط به این سرویس نیست.');
        }

        $pricing = app(OrderPricingService::class);
        $pricingPanel = $pricing->isAllCountries($order, $panel) ? $panel : null;
        $planPrice = $pricing->amount((float) $plan->price, (float) $plan->discount, $pricingPanel);

        try {
            $loyaltyQuote = app(CustomerLoyaltyService::class)->quote($user, (int) $panel->panel_type, $planPrice);
        } catch (\RuntimeException $e) {
            return $this->sendTemporaryMessage($e->getMessage());
        }
        $planPrice = $loyaltyQuote['amount'];
        if ($planPrice < 0 || $planPrice > 2147483647) return $this->purchaseError('مبلغ تمدید خارج از محدوده مجاز است؛ با پشتیبانی تماس بگیرید.');
        $price = number_format($planPrice);
        $detail['customer_loyalty_quote'] = $loyaltyQuote;

        $detail['plan-id'] = $plan->id;
        $detail['remark'] = (string) $order->remark;


        $payment = new Payment();
        $payment->user_id = $user->id;
        $payment->order_id = $orderId;
        $payment->price = $planPrice;
        $payment->status = 0;
        $payment->detail = $detail;
        $payment->type = 2;
        $payment->expired_at = Carbon::now()->addMinutes(10);
        $payment->save();

        $text = headTitle('🧾 پیش‌فاکتور تمدید');
        $remark = $this->escapeHtml($order->remark);
        $text .= "🏷 <b>ریمارک سرویس:</b> <code>{$remark}</code>
🌐 <b>تعرفه:</b>
<code>{$plan->name} | حجم: {$plan->bandwidth} GB | مبلغ:{$price} تومان</code>
💡 نحوه پرداخت را مشخص کنید:";

        $keyboard[] = [
            [
                'text' => 'کیف پول',
                'callback_data' => "type=paymentWallet|id={$payment->id}",
            ],
        ];

        $cartBeCart = Setting::where('key', 'cart_be_cart')->first();
        if (!is_null($cartBeCart) && $cartBeCart->value == 1) {
            $keyboard[] = [
                [
                    'text' => 'کارت به کارت',
                    'callback_data' => "type=paymentCartBeCart|id={$payment->id}",
                ],
            ];
        }

        $keyboard[] = [
            [
                'text' => '🔙 بازگشت',
                'callback_data' => "type=clientRenewOrder|id={$orderId}",
            ],
        ];
        $data = [
            'chat_id' => $this->chatId,
            'text' => rtlMessage(trim($text)),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function clientFinalRenew($data)
    {
        $payment = Payment::find($data['id'] ?? null);
        if (!$payment || (int) $payment->type !== 2) {
            return ['status' => false, 'message' => 'تراکنش مورد نظر یافت نشد.'];
        }

        $targetUser = User::find($payment->user_id);
        if (!$targetUser) {
            return ['status' => false, 'message' => 'کاربر مربوط به تراکنش یافت نشد.'];
        }

        $order = Orders::botManaged()->where('id', $payment->order_id)
            ->where('user_id', $payment->user_id)
            ->first();
        if (!$order || !app(OrderLifecycleService::class)->canRenew($order)) {
            return ['status' => false, 'message' => '❌ مهلت ۷ روزه تمدید این سفارش به پایان رسیده است.'];
        }

        $adminMethod = 'toUser';
        $userMethod = 'toUser';

        $transactionChannel = Setting::where('key', 'cart_be_cart_id')->first();
        $channelId = (!is_null($transactionChannel) && !empty($transactionChannel->value))
            ? $transactionChannel->value
            : optional(User::where('is_admin', 1)->first())->tel_id;

        if (!$channelId) {
            return ['status' => false, 'message' => '❌ مقصد ارسال رسید یافت نشد.'];
        }
        if ($payment->method == 'cart-be-cart') {
            $adminMethod = 'edit';
            $this->sendAdminPaymentReceipt($payment, 'processing', $channelId);
        }
        if ($payment->method == 'wallet') {

            $remark = $this->escapeHtml($order->remark);
            $caption = headTitle('✅ تأیید پرداخت و تحویل سفارش')."🏷 <b>ریمارک سرویس:</b> <code>{$remark}</code>\n\n⏳ در حال پردازش سفارش هستیم...\nلطفاً چند لحظه صبر کنید.";

            $this->sendMessage([
                'chat_id' => $targetUser->tel_id,
                'text' => $caption,
                'parse_mode' => 'HTML',
            ], 'message');

            $userMethod = 'edit';
        }

        $plan = Plans::find($payment->detail['plan-id']);
        $panel = Panels::find($order->panel_id);

        if (!$targetUser || !$plan || !$panel) {
            return ['status' => false, 'message' => 'اطلاعات لازم برای تمدید کامل نیست.'];
        }

        return $this->renewClient($panel, $order, $plan, $targetUser, $payment, $adminMethod, $channelId);
    }

    protected function renewClient($panel, $order, $plan, $targetUser, $payment, $adminMethod, $channelId)
    {
        $paymentType = __('payment.type.' . $payment->type);
        $remark = $this->escapeHtml($order->remark);
        $remarkLine = "🏷 <b>ریمارک سرویس:</b> <code>{$remark}</code>\n";
        if ($panel->system_type == 'pasarguard') {


            $pasarGuard = new PasarGuard([
                'url' => $panel->url,
                'username' => $panel->username,
                'password' => $panel->password,
                'id' => $panel->id,
            ]);
            if (!$pasarGuard->checkConnection()) {
                return [
                    'status' => false,
                    'message' => $pasarGuard->getLoginStatus()['message'],
                ];
            }
            $result = $pasarGuard->getUserById($order->uid);
            if (!is_array($result) || ($result['status'] ?? null) === false
                || empty($result['id']) || !array_key_exists('expire', $result) || !is_numeric($result['data_limit'] ?? null)) {
                return is_array($result) && ($result['status'] ?? null) === false
                    ? $result : ['status' => false, 'message' => 'Invalid PasarGuard user response'];
            }

            $currentExpire = !empty($result['expire'])
                ? Carbon::parse($result['expire'])
                : Carbon::parse($order->expire_at);
            $renewalBase = $currentExpire->isFuture() ? $currentExpire : now();
            $expire = $renewalBase->copy()->addDays((int) $plan->days)->timezone(config('app.timezone'));
            $band = gbToByte($plan->bandwidth);

            $data = [
                'status' => 'active',
                'expire' => $expire->copy()->utc()->toISOString(),
                'data_limit' => (int) $result['data_limit'] + $band,
            ];

            $result = app(PasarGuardPaymentService::class)->updateAccount($pasarGuard, $payment, (string) $order->uid, $result, $data, (int) $panel->id);

            if (is_array($result) && !empty($result['id']) && ($result['status'] ?? false) !== false) {

                $order->expire_at = Carbon::parse($result['expire'] ?? $result['_applied_params']['expire'] ?? $expire)->timezone(config('app.timezone'));
                $order->status = Orders::STATUS_ACTIVE;
                $order->reminded = 0;
                $orderDetail = is_array($order->detail) ? $order->detail : [];
                $lifecycleDetail = is_array($orderDetail['lifecycle'] ?? null) ? $orderDetail['lifecycle'] : [];
                unset($lifecycleDetail['remote_disabled'], $lifecycleDetail['cancelled_at']);
                $lifecycleDetail['provider_status'] = $result['status'] ?? 'active';
                $orderDetail['lifecycle'] = $lifecycleDetail;
                $order->detail = $orderDetail;
                $order->save();

                $caption = headTitle('✅ نتیجهٔ تمدید سرویس')."تمدید سرویس با موفقیت انجام شد.\n\n{$remarkLine}";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $targetUser->tel_id,
                    'text' => $caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=clientSingleOrder|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');


                $this->sendAdminPaymentReceipt($payment, 'approved', $channelId);
            } else {
                $failure = is_array($result) && ($result['status'] ?? null) === false
                    ? $result : ['status' => false, 'message' => 'Invalid PasarGuard update response'];
                return $failure;
            }
        } else {
            $loginData = [
                'username' => $panel->username,
                'password' => $panel->password,
                'url' => $panel->url,
            ];
            $session = loginToSanaie($loginData);

            $clientRequestData = [
                'sessionCookie' => $session['session'],
                'serverUrl' => $panel->url,
                'uuid' => $order->uid,
            ];

            $clientData = getClient($clientRequestData)['obj'][0];
            $band = gbToByte($plan->bandwidth);

            $currentExpire = !empty($clientData['expiryTime'])
                ? Carbon::createFromTimestampMs($clientData['expiryTime'])->timezone('Asia/Tehran')
                : Carbon::parse($order->expire_at);
            $renewalBase = $currentExpire->isFuture() ? $currentExpire : now();
            $expire = $renewalBase->copy()->addDays((int) $plan->days);

            $expiryTimestamp = $expire->timestamp * 1000;

            $result = [
                'serverUrl' => $panel->url,
                'sessionCookie' => $session['session'],
                'inboundId' => $clientData['inboundId'],
                'uuid' => $order->uid,
                'email' => $clientData['email'],
                'expiryTimestamp' => $expiryTimestamp,
                'limitIp' => 0,
                'subId' => $clientData['subId'],
                'totalGB' => $clientData['total'] + $band,
            ];

            $result = updateClient($result);

            if (is_array($result) && ($result['success'] ?? false)) {


                $order->expire_at = $expire;
                $order->status = Orders::STATUS_ACTIVE;
                $order->reminded = 0;
                $orderDetail = is_array($order->detail) ? $order->detail : [];
                $lifecycleDetail = is_array($orderDetail['lifecycle'] ?? null) ? $orderDetail['lifecycle'] : [];
                unset($lifecycleDetail['remote_disabled'], $lifecycleDetail['cancelled_at']);
                $orderDetail['lifecycle'] = $lifecycleDetail;
                $order->detail = $orderDetail;
                $order->save();

                $caption = headTitle('✅ نتیجهٔ تمدید سرویس')."تمدید سرویس با موفقیت انجام شد.\n\n{$remarkLine}";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $targetUser->tel_id,
                    'text' => $caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=clientSingleOrder|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');


                $this->sendAdminPaymentReceipt($payment, 'approved', $channelId);

            } else {
                $this->refundPaymentToWallet($payment, $targetUser, 'renew_failed');

                $caption = headTitle('❌ نتیجهٔ تمدید سرویس')."تمدید سرویس ناموفق بود.

متاسفانه عملیات تمدید سرویس شما با خطا مواجه شد.

💰 مبلغ پرداختی شما به کیف پول بازگردانده شد.

📄 <b>شماره تراکنش:</b> <code>{$payment->id}</code>
💳 <b>مبلغ بازگشتی:</b> <code>{$payment->price}</code>

✅ موجودی کیف پول شما با موفقیت شارژ شد.";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $targetUser->tel_id,
                    'text' => $caption,
                    'parse_mode' => 'HTML',
                ], 'message');

                return $this->sendAdminPaymentReceipt($payment, 'refunded', $channelId);

            }
        }
    }

    protected function clientBuyExtra($data)
    {
        if (!app(\App\Services\BotCatalogService::class)->enabled('extra')) return $this->purchaseError('این قابلیت فعلاً از سمت مدیریت غیرفعال است.');

        $order = Orders::botManaged()->where('id', $data['id'] ?? null)
            ->where('user_id', $this->user->id)
            ->first();
        if (!$order || !app(OrderLifecycleService::class)->canBuyExtra($order)) {
            return $this->sendTemporaryMessage('خرید حجم برای این سفارش امکان‌پذیر نیست.');
        }
        $panel = Panels::find($order->panel_id);

        if (!$panel) {
            return $this->sendTemporaryMessage('پنل مربوط به سفارش یافت نشد.');
        }

        $service = Service::find($panel->panel_type);
        if (is_null($service)) {
            return $this->sendTemporaryMessage('سرویس مورد نظر یافت نشد');
        }

        $text = headTitle("خرید حجم اضافه");
        $remark = $this->escapeHtml($order->remark);
        $text .= "🏷 <b>ریمارک سرویس:</b> <code>{$remark}</code>\n\n";
        $text .= "💡 لطفاً یکی از گزینه زیر را انتخاب کنید:";


        $allowSellExtra = Setting::where('key', 'extra')->first();
        if (!is_null($allowSellExtra) && $allowSellExtra->value != 1) {
            return $this->home();
        }

        $list = ExtraBandwidth::where('type', $service->id)->where('status', 1)->paginate(20);
        $perGbPrice = $service->price_per_gb;
        $pricing = app(OrderPricingService::class);
        $pricingPanel = $pricing->isAllCountries($order, $panel) ? $panel : null;
        $unitPrice = number_format($pricing->amount((float) $perGbPrice, 0, $pricingPanel));
        $text .= "\n💰 نرخ پایه هر گیگ: {$unitPrice} تومان";

        $keyboard = [];
        if (count($list) > 0) {

            foreach ($list as $item) {
                $name = !is_null($item->name) ? $item->name : 'بدون نام';
                $planPrice = $pricing->amount((float) $item->name * $perGbPrice, (float) $item->discount, $pricingPanel);

                try {
                    $price = number_format(app(CustomerLoyaltyService::class)->quote($this->user, (int) $service->id, $planPrice)['amount']);
                } catch (\RuntimeException $e) {
                    return $this->sendTemporaryMessage($e->getMessage());
                }
                $keyboard[] = [
                    [
                        'text' => "{$name} GB | {$price} تومان",
                        'callback_data' => "type=clientSubmitExtra|o_id={$order->id}|ex_id=$item->id",
                    ],
                ];
            }
        }


        $keyboard[] = $this->clientFooterButtons("type=clientSingleOrder|id={$order->id}");
        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];
        $this->deleteChat();
        $this->method = 'toUser';
        return $this->sendMessage($data, 'message');
    }

    protected function clientSubmitExtra($data)
    {
        if (!app(\App\Services\BotCatalogService::class)->enabled('extra')) return $this->purchaseError('این قابلیت فعلاً از سمت مدیریت غیرفعال است.');

        $orderId = $data['o_id'];
        $extraId = $data['ex_id'];
        $user = $this->user;

        $order = Orders::botManaged()->where('id', $orderId)
            ->where('user_id', $user->id)
            ->first();
        if (!$order || !app(OrderLifecycleService::class)->canBuyExtra($order)) {
            return $this->sendTemporaryMessage('خرید حجم برای این سفارش امکان‌پذیر نیست.');
        }
        $panel = Panels::find($order->panel_id);
        $extra = ExtraBandwidth::where('status', 1)->find($extraId);
        if (!$panel || !$extra) {
            return $this->sendTemporaryMessage('اطلاعات خرید حجم کامل نیست.');
        }
        $service = Service::find($extra->type);
        if (is_null($service)) {
            return $this->sendTemporaryMessage('سرویس مورد نظر یافت نشد');
        }
        if ((string) $service->id !== (string) $panel->panel_type) {
            return $this->sendTemporaryMessage('حجم اضافی انتخاب‌شده مربوط به این سرویس نیست.');
        }
        $perGbPrice = $service->price_per_gb;

        $pricing = app(OrderPricingService::class);
        $pricingPanel = $pricing->isAllCountries($order, $panel) ? $panel : null;
        $extraPrice = $pricing->amount((float) $extra->name * $perGbPrice, (float) $extra->discount, $pricingPanel);

        try {
            $loyaltyQuote = app(CustomerLoyaltyService::class)->quote($user, (int) $service->id, $extraPrice);
        } catch (\RuntimeException $e) {
            return $this->sendTemporaryMessage($e->getMessage());
        }
        $extraPrice = $loyaltyQuote['amount'];
        if ($extraPrice < 0 || $extraPrice > 2147483647) return $this->purchaseError('مبلغ حجم اضافه خارج از محدوده مجاز است؛ با پشتیبانی تماس بگیرید.');
        $price = number_format($extraPrice);
        $detail['customer_loyalty_quote'] = $loyaltyQuote;

        $detail['extra-id'] = $extra->id;
        $detail['remark'] = (string) $order->remark;

        $payment = new Payment();
        $payment->user_id = $user->id;
        $payment->order_id = $orderId;
        $payment->price = $extraPrice;
        $payment->status = 0;
        $payment->detail = $detail;
        $payment->type = 3;
        $payment->expired_at = Carbon::now()->addMinutes(10);
        $payment->save();

        $text = headTitle('🧾 پیش‌فاکتور حجم اضافه');
        $remark = $this->escapeHtml($order->remark);

        $text .= "🛒 <b>خلاصه سفارش شما</b>

📦 <b>نوع سرویس:</b>
خرید حجم

🏷 <b>ریمارک سرویس:</b>
<code>{$remark}</code>

🌐 <b>حجم انتخابی:</b>
<code>{$extra->name} گیگابایت</code>

💰 <b>مبلغ قابل پرداخت:</b>
<code>{$price}</code>

━━━━━━━━━━━━━━━━━━

🔻 لطفاً روش پرداخت مورد نظر خود را انتخاب کنید:";

        $keyboard[] = [
            [
                'text' => 'کیف پول',
                'callback_data' => "type=paymentWallet|id={$payment->id}",
            ],
        ];

        $cartBeCart = Setting::where('key', 'cart_be_cart')->first();
        if (!is_null($cartBeCart) && $cartBeCart->value == 1) {
            $keyboard[] = [
                [
                    'text' => 'کارت به کارت',
                    'callback_data' => "type=paymentCartBeCart|id={$payment->id}",
                ],
            ];
        }

        $keyboard[] = [
            [
                'text' => '🔙 بازگشت',
                'callback_data' => "type=clientBuyExtra|id={$orderId}",
            ],
        ];
        $data = [
            'chat_id' => $this->chatId,
            'text' => rtlMessage(trim($text)),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function clientFinalExtra($data)
    {

        $payment = Payment::find($data['id'] ?? null);
        if (!$payment || (int) $payment->type !== 3) {
            return ['status' => false, 'message' => 'تراکنش مورد نظر یافت نشد.'];
        }
        $targetUser = User::find($payment->user_id);
        if (!$targetUser) {
            return ['status' => false, 'message' => 'کاربر مربوط به تراکنش یافت نشد.'];
        }

        $order = Orders::botManaged()->where('id', $payment->order_id)
            ->where('user_id', $payment->user_id)
            ->first();
        if (!$order || !app(OrderLifecycleService::class)->canBuyExtra($order)) {
            return ['status' => false, 'message' => 'خرید حجم برای این سفارش امکان‌پذیر نیست.'];
        }

        $adminMethod = 'toUser';
        $userMethod = 'toUser';

        $transactionChannel = Setting::where('key', 'cart_be_cart_id')->first();
        $channelId = (!is_null($transactionChannel) && !empty($transactionChannel->value))
            ? $transactionChannel->value
            : optional(User::where('is_admin', 1)->first())->tel_id;

        if (!$channelId) {
            return ['status' => false, 'message' => '❌ مقصد ارسال رسید یافت نشد.'];
        }
        if ($payment->method == 'cart-be-cart') {
            $adminMethod = 'edit';
            $this->sendAdminPaymentReceipt($payment, 'processing', $channelId);
        }
        if ($payment->method == 'wallet') {

            $remark = $this->escapeHtml($order->remark);
            $caption = headTitle('✅ تأیید پرداخت و تحویل سفارش')."🏷 <b>ریمارک سرویس:</b> <code>{$remark}</code>\n\n⏳ در حال پردازش سفارش هستیم...\nلطفاً چند لحظه صبر کنید.";

            $this->sendMessage([
                'chat_id' => $targetUser->tel_id,
                'text' => $caption,
                'parse_mode' => 'HTML',
            ], 'message');

            $userMethod = 'edit';
        }

        $extra = ExtraBandwidth::find($payment->detail['extra-id']);
        $panel = Panels::find($order->panel_id);

        if (!$targetUser || !$extra || !$panel) {
            return ['status' => false, 'message' => 'اطلاعات لازم برای خرید حجم کامل نیست.'];
        }

        return $this->ExtraClient($panel, $order, $extra, $targetUser, $payment, $adminMethod, $channelId);
    }

    protected function ExtraClient($panel, $order, $extra, $targetUser, $payment, $adminMethod, $channelId)
    {
        $remark = $this->escapeHtml($order->remark);
        $remarkLine = "🏷 <b>ریمارک سرویس:</b> <code>{$remark}</code>\n";

        if ($panel->system_type == 'pasarguard') {
            $pasarGuard = new PasarGuard([
                'url' => $panel->url,
                'username' => $panel->username,
                'password' => $panel->password,
                'id' => $panel->id,
            ]);
            if (!$pasarGuard->checkConnection()) {
                return [
                    'status' => false,
                    'message' => $pasarGuard->getLoginStatus()['message'],
                ];
            }
            $result = $pasarGuard->getUserById($order->uid);
            if (!is_array($result) || ($result['status'] ?? null) === false
                || empty($result['id']) || !is_numeric($result['data_limit'] ?? null)) {
                return is_array($result) && ($result['status'] ?? null) === false
                    ? $result : ['status' => false, 'message' => 'Invalid PasarGuard user response'];
            }

            $band = gbToByte($extra->name);
            $data = [
                'data_limit' => (int) $result['data_limit'] + $band,
            ];
            // Buying traffic must not move the expiry or start an on-hold service.
            $wasOnHold = ($result['status'] ?? '') === Orders::STATUS_ON_HOLD;
            if (!$wasOnHold) $data['status'] = 'active';
            $result = app(PasarGuardPaymentService::class)->updateAccount($pasarGuard, $payment, (string) $order->uid, $result, $data, (int) $panel->id);

            if (is_array($result) && !empty($result['id']) && ($result['status'] ?? false) !== false) {
                $order->status = ($result['status'] ?? ($wasOnHold ? 'on_hold' : 'active')) === 'on_hold'
                    ? Orders::STATUS_ON_HOLD : Orders::STATUS_ACTIVE;
                if ($order->status === Orders::STATUS_ON_HOLD) $order->expire_at = null;
                $orderDetail = $order->detail ?? [];
                $orderDetail['lifecycle']['provider_status'] = $result['status'] ?? $order->status;
                $order->detail = $orderDetail;
                $order->reminded = 0;
                $order->save();
                $caption = headTitle('✅ نتیجهٔ خرید حجم')."خرید حجم سرویس با موفقیت انجام شد.\n\n{$remarkLine}";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $targetUser->tel_id,
                    'text' => $caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=clientSingleOrder|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');


                $this->sendAdminPaymentReceipt($payment, 'approved', $channelId);
            } else {
                $failure = is_array($result) && ($result['status'] ?? null) === false
                    ? $result : ['status' => false, 'message' => 'Invalid PasarGuard update response'];
                return $failure;
            }
        } else {
            $loginData = [
                'username' => $panel->username,
                'password' => $panel->password,
                'url' => $panel->url,
            ];
            $session = loginToSanaie($loginData);

            $clientRequestData = [
                'sessionCookie' => $session['session'],
                'serverUrl' => $panel->url,
                'uuid' => $order->uid,
            ];

            $clientData = getClient($clientRequestData)['obj'][0];
            $band = gbToByte($extra->name);


            $expiryTimestamp = $clientData['expiryTime'];

            $result = [
                'serverUrl' => $panel->url,
                'sessionCookie' => $session['session'],
                'inboundId' => $clientData['inboundId'],
                'uuid' => $order->uid,
                'email' => $clientData['email'],
                'expiryTimestamp' => $expiryTimestamp,
                'limitIp' => 0,
                'subId' => $clientData['subId'],
                'totalGB' => $clientData['total'] + $band,
            ];

            $result = updateClient($result);

            if (is_array($result) && ($result['success'] ?? false)) {

                $order->status = Orders::STATUS_ACTIVE;
                $order->reminded = 0;
                $order->save();

                $caption = headTitle('✅ نتیجهٔ خرید حجم')."خرید حجم سرویس با موفقیت انجام شد.\n\n{$remarkLine}";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $targetUser->tel_id,
                    'text' => $caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=clientSingleOrder|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');

                $this->sendAdminPaymentReceipt($payment, 'approved', $channelId);

            } else {
                $this->refundPaymentToWallet($payment, $targetUser, 'extra_failed');

                $caption = headTitle('❌ نتیجهٔ خرید حجم')."خرید حجم ناموفق بود.

متاسفانه عملیات خرید حجم شما با خطا مواجه شد.

💰 مبلغ پرداختی شما به کیف پول بازگردانده شد.

📄 <b>شماره تراکنش:</b> <code>{$payment->id}</code>
💳 <b>مبلغ بازگشتی:</b> <code>{$payment->price}</code>

✅ موجودی کیف پول شما با موفقیت شارژ شد.";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $targetUser->tel_id,
                    'text' => $caption,
                    'parse_mode' => 'HTML',
                ], 'message');

                return $this->sendAdminPaymentReceipt($payment, 'refunded', $channelId);

            }
        }

    }


    protected function profile()
    {
        $user = $this->user;
        $balance = number_format($user->balance);
        $text = headTitle('👤 حساب کاربری شما');
        $telId = htmlspecialchars(CustomerLoyaltyService::persianNumber((string) $user->tel_id), ENT_QUOTES, 'UTF-8');
        $text .= "🆔 شناسه تلگرام: {$telId}";
        $text .= app(CustomerLoyaltyService::class)->profileText($user);
        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => '💰 موجودی', 'callback_data' => 'ignore'],
                        ['text' => "{$balance}", 'callback_data' => 'ignore'],
                    ],
                    [
                        ['text' => 'اتصال حساب', 'callback_data' => 'type=connectAccount'],
                    ] ,
                    [
                        ['text' => '⬅️ برگشت', 'callback_data' => 'type=home'],
                    ]
                ]
            ])
        ];
        $this->method = 'edit';
        return $this->sendMessage($data, 'message');
    }


    /**
     * Client Area
     */


    /**
     * Admin Area
     */


    // Users List
    protected function adminUserList($type)
    {
        $page = $type['page'] ?? 1;
        $filter = $type['filter'] ?? null;
        $search = $type['search'] ?? null;

        $query = User::query();

        /*
        |--------------------------------------------------------------------------
        | Filters
        |--------------------------------------------------------------------------
        */

        switch ($filter) {

            case 'admins':
                $query->where('is_admin', 1);
                break;

            case 'resellers':
                $query->where('is_seller', 1);
                break;

            case 'normal':
                $query->where('is_admin', 0)
                    ->where('is_seller', 0);
                break;
        }

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */

        if (!empty($search)) {

            $query->where(function ($q) use ($search) {

                $q->where('tel_id', 'LIKE', "%{$search}%")
                    ->orWhere('username', 'LIKE', "%{$search}%")
                    ->orWhere('first_name', 'LIKE', "%{$search}%")
                    ->orWhere('last_name', 'LIKE', "%{$search}%");
            });
        }

        $users = $query
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'page', $page);

        /*
        |--------------------------------------------------------------------------
        | Text
        |--------------------------------------------------------------------------
        */

        $text = headTitle("👥مدیریت کاربران");
        $text .= "🔎 جستجو بر اساس:
• آیدی تلگرام
• نام کاربری
• نام و نام خانوادگی

📌 برای مشاهده جزئیات،
روی کاربر موردنظر کلیک کنید.
";

        if ($filter) {
            $text .= "📌 فیلتر فعال: <code>{$filter}</code>\n\n";
        }

        $keyboard = [];
        $row = [];

        /*
        |--------------------------------------------------------------------------
        | User Buttons
        |--------------------------------------------------------------------------
        */

        foreach ($users as $user) {

            $name = trim(
                ($user->first_name ?? '') . ' ' .
                ($user->last_name ?? '')
            );


            $username = !empty($user->username)
                ? "@{$user->username}"
                : 'بدون یوزرنیم';

            $btnText = !empty($name) ? "{$name}" : "{$username}";

            $row[] = [
                'text' => $btnText,
                'callback_data' => "type=adminUserDetail|id={$user->id}"
            ];

            // دو ستونه
            if (count($row) == 2) {
                $keyboard[] = $row;
                $row = [];
            }
        }

        // باقی‌مانده
        if (!empty($row)) {
            $keyboard[] = $row;
        }


        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        $pagination = [];

        if ($users->currentPage() > 1) {

            $pagination[] = [
                'text' => '⬅️ قبلی',
                'callback_data' => 'type=adminUserList|page=' . ($page - 1)
            ];
        } else {
            $pagination[] = [
                'text' => '⬅️ قبلی',
                'callback_data' => 'ignore',
                'style' => 'danger'
            ];
        }

// شماره صفحه وسط
        $pagination[] = [
            'text' => "📄 {$users->currentPage()} / {$users->lastPage()}",
            'callback_data' => 'ignore',
            'style' => 'success'
        ];

        if ($users->hasMorePages()) {

            $pagination[] = [
                'text' => 'بعدی ➡️',
                'callback_data' => 'type=adminUserList|page=' . ($page + 1)
            ];
        } else {
            $pagination[] = [
                'text' => 'بعدی ➡️',
                'callback_data' => 'ignore',
                'style' => 'danger'
            ];
        }

        $keyboard[] = $pagination;

        /*
        |--------------------------------------------------------------------------
        | Filter Buttons
        |--------------------------------------------------------------------------
        */
        $keyboard[] = [
            [
                'text' => 'جستجو',
                'callback_data' => 'type=adminUserSearch',
                'style' => 'primary'
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Home Button
        |--------------------------------------------------------------------------
        */

        $keyboard[] = $this->adminFooterButtons('type=admin-home');

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function adminUserSearch($type)
    {
        $text = headTitle("👥جستجو کاربران");
        $text .= "🔎 جستجو بر اساس:
• آیدی تلگرام
• نام کاربری
• نام و نام خانوادگی

📌 برای مشاهده جزئیات،
روی کاربر موردنظر کلیک کنید.
";

        $keyboard[] = $this->adminFooterButtons('type=adminUserList');

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];
        $this->updatePath('adminUserList');

        return $this->sendMessage($data, 'message');
    }

    protected function adminUserDetail($type = null)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $id = $type['id'];

        $currentUser = $this->user;

        $user = User::find($id);

        if (is_null($user)) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد');
        }

        /*
        |--------------------------------------------------------------------------
        | User Info
        |--------------------------------------------------------------------------
        */

        $fullName = trim(
            ($user->first_name ?? '') . ' ' .
            ($user->last_name ?? '')
        );

        if (empty($fullName)) {
            $fullName = '—';
        }

        $username = !empty($user->username)
            ? '@' . $user->username
            : '—';

        $balance = number_format((float)$user->balance);

        $status = match ((int)$user->status) {
            1 => '🟢 فعال',
            -1 => '🔴 غیرفعال',
            default => '🟡 محدود',
        };

        $isAdmin = ((int)$user->is_admin === 1)
            ? '✅'
            : '❌';

        $isSeller = ((int)$user->is_seller === 1)
            ? '✅'
            : '❌';

//        $lastOnline = !empty($user->updated_at)
//            ? jdate($user->updated_at)->ago()
//            : '—';

        /*
        |--------------------------------------------------------------------------
        | Text
        |--------------------------------------------------------------------------
        */

        $text = headTitle("👤پروفایل کاربر");

        $text .= "🪪 <b>نام کامل:</b>\n";
        $text .= "<code>{$fullName}</code>\n\n";

        $text .= "👤 <b>نام کاربری:</b>\n";
        $text .= "<code>{$username}</code>\n\n";

        $text .= "💰 <b>موجودی کیف پول:</b>\n";
        $text .= "<code>{$balance}</code> تومان\n\n";

        $text .= "📡 <b>وضعیت حساب:</b>\n";
        $text .= "{$status}\n\n";

        $text .= "🆔 <b>تلگرام آیدی:</b>\n";
        $text .= "<code>{$user->tel_id}</code>\n\n";

//        $text .= "⏳ <b>آخرین فعالیت:</b>\n";
//        $text .= "<code>{$lastOnline}</code>\n\n";

        $text .= "👮 <b>دسترسی ادمین:</b> {$isAdmin}\n";
        $text .= "💼 <b>وضعیت فروشنده:</b> {$isSeller}\n";

        /*
        |--------------------------------------------------------------------------
        | Keyboard
        |--------------------------------------------------------------------------
        */

        $keyboard = [
            [
                [
                    'text' => '💰 ویرایش موجودی',
                    'callback_data' => "type=adminUserBalance|id={$user->id}"
                ],
                [
                    'text' => '🛒 سفارشات کاربر',
                    'callback_data' => "type=adminOrdersList|userId={$user->id}"
                ]
            ],

            [
                [
                    'text' => '⚙️ تنظیمات کاربر',
                    'callback_data' => "type=adminUserSettings|id={$user->id}"
                ],
                [
                    'text' => '💳 تراکنش‌های کیف پول',
                    'callback_data' => "type=adminWalletTransactions|id={$user->id}"
                ]
            ],

            [
                [
                    'text' => '✉️ ارسال پیام',
                    'callback_data' => "type=adminUserSendMessage|id={$user->id}"
                ],
                [
                    'text' => ((int)$user->status === 1)
                        ? '🔴 غیرفعال کردن'
                        : '🟢 فعال کردن',

                    'callback_data' => "type=adminToggleUserStatus|id={$user->id}"
                ]
            ],
            [
                [
                    'text' => '⬅️ بازگشت',
                    'callback_data' => 'type=adminUserList'
                ]
            ],

            [
                [
                    'text' => '🏠 منو اصلی',
                    'callback_data' => 'type=admin-home'
                ]
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Send Message
        |--------------------------------------------------------------------------
        */

        $keyboard[] = [[
            'text' => '📋 همه تراکنش‌ها / پیگیری تحویل',
            'callback_data' => "type=adminUserPayments|id={$user->id}",
        ]];
        if ((int) $user->is_seller !== 1) {
            $text .= app(CustomerLoyaltyService::class)->profileText($user);
            array_unshift($keyboard, [['text' => 'تخفیف ثابت حساب', 'callback_data' => 'type=adminCustomerDiscount|id='.$user->id]]);
        }
        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function adminUserBalance($type)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $id = $type['id'];

        $user = User::find($id);

        if (!$user) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد');
        }

        $username = $user->username ? "@{$user->username}" : '—';
        $balance = number_format($user->balance);
        $text = headTitle("💰 مدیریت موجودی کیف پول");

        $text .= "👤 کاربر:\n<code>{$username}</code>\n\n";
        $text .= "⚙️ لطفا یکی از گزینه‌های زیر را انتخاب کنید:\n موجودی کیف پول{$balance}";

        $keyboard[] =
            [
                [
                    'text' => '➕ شارژ کیف پول',
                    'callback_data' => "type=adminUserBalanceAction|id={$id}|value=increment",
                    'style' => 'success'
                ],
                [
                    'text' => '➖ کسر از کیف پول',
                    'callback_data' => "type=adminUserBalanceAction|id={$id}|value=decrement",
                    'style' => 'danger'
                ],
            ];
        $keyboard[] = [[
            'text' => '📋 لیست تراکنش‌های کیف پول',
            'callback_data' => "type=adminWalletTransactions|id={$id}",
        ]];
        $keyboard[] = $this->adminFooterButtons("type=adminUserDetail|id={$id}");

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function adminUserBalanceAction($type = null)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $action = $type['value'];
        $id = $type['id'];

        $user = $this->user;

        $this->updatePath('adminUserBalanceActionBalance');

        $telDetail = $user->tel_detail ?? [];

        $telDetail['user-action'] = $action;
        $telDetail['user-id'] = $id;

        $user->tel_detail = $telDetail;
        $user->save();

        /*
        |--------------------------------------------------------------------------
        | Text
        |--------------------------------------------------------------------------
        */

        if ($action == 'increment') {
            $text = headTitle("💰 افزایش موجودی کاربر");

            $text .= "✏️ لطفا مبلغی که می‌خواهید\n";
            $text .= "به کیف پول کاربر اضافه شود را وارد کنید.";
        } else {
            $text = headTitle("💰 کاهش موجودی کاربر");
            $text .= "✏️ لطفا مبلغی که می‌خواهید\n";
            $text .= "از کیف پول کاربر کسر شود را وارد کنید.";
        }

        /*
        |--------------------------------------------------------------------------
        | Keyboard
        |--------------------------------------------------------------------------
        */

        $keyboard = [
            [
                [
                    'text' => '📂 انصراف',
                    'style' => 'danger',
                    'callback_data' => "type=adminUserDetail|id={$id}"
                ],
                [
                    'text' => '🏠 منو اصلی',
                    'callback_data' => 'type=admin-home'
                ]
            ]
        ];

        /*
        |--------------------------------------------------------------------------
        | Send Message
        |--------------------------------------------------------------------------
        */

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function adminUserBalanceActionBalance()
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $validator = Validator::make(['amount' => $this->text], [
            'amount' => ['required', 'integer', 'between:1,2000000000'],
        ], [
            'amount.required' => '❌ مبلغ را وارد کنید.',
            'amount.integer' => '❌ مبلغ باید یک عدد صحیح باشد.',
            'amount.min' => '❌ مبلغ باید بیشتر از صفر باشد.',
        ]);
        if ($validator->fails()) {
            return $this->sendTemporaryMessage($validator->errors()->first());
        }

        $balance = (int) $this->text;

        $user = $this->user;

        $action = $user->tel_detail['user-action'] ?? '';
        $id = $user->tel_detail['user-id'] ?? 0;

        $targetUser = User::find($id);

        if (!$targetUser) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد');
        }

        if (!in_array($action, ['increment', 'decrement'], true)) {
            return $this->sendTemporaryMessage('عملیات کیف پول نامعتبر است.');
        }

        $direction = $action === 'increment' ? 'credit' : 'debit';
        $result = DB::transaction(function () use ($user, $targetUser, $direction, $balance, $action, $id) {
            $admin = User::whereKey($user->id)->lockForUpdate()->first();
            if (!$admin || (int) $admin->is_admin !== 1 || $admin->path !== 'adminUserBalanceActionBalance'
                || ($admin->tel_detail['user-action'] ?? '') !== $action || (int) ($admin->tel_detail['user-id'] ?? 0) !== (int) $id) {
                return ['ok' => false, 'message' => 'این مرحله قبلاً پردازش یا لغو شده است؛ کاربر را دوباره باز کنید.'];
            }
            $target = User::whereKey($targetUser->id)->lockForUpdate()->first();
            if ($direction === 'credit' && (int) $target->balance + $balance > 2147483647) return ['ok' => false, 'message' => 'موجودی نهایی از محدوده مجاز بیشتر است.'];
            $result = app(WpSyncService::class)->adminWalletAdjust($target, $direction, $balance, '', ['admin_id' => $admin->id]);
            if ($result['ok'] ?? false) {
                $detail = $admin->tel_detail ?? []; unset($detail['user-action'], $detail['user-id']);
                // Only update input state, including when the admin adjusts their own wallet.
                User::whereKey($admin->id)->update(['path' => 'start', 'tel_detail' => $detail]);
            }
            return $result;
        });
        $this->user->refresh();
        if (!($result['ok'] ?? false)) {
            return $this->sendTemporaryMessage($result['message'] ?? 'عملیات کیف پول انجام نشد.');
        }
        $operationText = $action === 'increment' ? '➕ افزایش موجودی' : '➖ کاهش موجودی';

        // رفرش دیتا
        $targetUser->refresh();

        $text = headTitle("💰تراکنش موجودی کاربر");


        $text .= "⚙️ <b>نوع عملیات:</b>\n<code>{$operationText}</code>\n\n";

        $text .= "💵 <b>مقدار تغییر:</b>\n<code>{$balance}</code>\n\n";

        $text .= "💰 <b>موجودی جدید کاربر:</b>\n<code>{$targetUser->balance}</code>\n\n";

        $text .= "✅ <b>وضعیت:</b> با موفقیت انجام شد";

        $keyboard = [
            [
                [
                    'text' => '🏠 منو اصلی',
                    'callback_data' => 'type=admin-home'
                ],
                [
                    'text' => '👤 جزئیات کاربر',
                    'callback_data' => "type=adminUserDetail|id={$id}"
                ]
            ]
        ];

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function adminUserSettings($type)
    {
        $id = $type['id'];

        $targetUser = User::find($id);

        if (!$targetUser) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد');
        }

        $username = $targetUser->username ? "@{$targetUser->username}" : '—';

        /*
        |--------------------------------------------------------------------------
        | Buttons
        |--------------------------------------------------------------------------
        */

        $isAdmin = (int)$targetUser->is_admin === 1;
        $isSeller = (int)$targetUser->is_seller === 1;

        $keyboard = [

            [
                [
                    'text' => '👮 دسترسی ادمین',
                    'callback_data' => 'ignore',
                    'style' => 'primary'
                ]
            ],

            [
                [
                    'text' => $isAdmin ? 'فعال ✅' : 'فعال',
                    'callback_data' => "type=adminUserIsAdmin|id={$id}|value=1",
                ],
                [
                    'text' => !$isAdmin ? 'غیرفعال ❌' : 'غیرفعال',
                    'callback_data' => "type=adminUserIsAdmin|id={$id}|value=0",
                ],
            ],

            [
                [
                    'text' => '💼 دسترسی فروشنده',
                    'callback_data' => 'ignore',
                    'style' => 'primary'
                ]
            ],

            [
                [
                    'text' => $isSeller ? 'فعال ✅' : 'فعال',
                    'callback_data' => "type=adminUserIsSeller|id={$id}|value=1",
                ],
                [
                    'text' => !$isSeller ? 'غیرفعال ❌' : 'غیرفعال',
                    'callback_data' => "type=adminUserIsSeller|id={$id}|value=0",
                ],
            ],

            [
                [
                    'text' => '🎁 درصد تخفیف فروشنده',
                    'callback_data' => "type=adminUserSellerDiscount|id={$id}",
                    'style' => 'primary'
                ],
                [
                    'text' => 'اتصال‌های فروشنده (قدیمی)',
                    'callback_data' => "type=adminUserSellerInbounds|id={$id}",
                    'style' => 'primary'
                ]
            ],

            [
                [
                    'text' => '📂 انصراف',
                    'callback_data' => "type=adminUserDetail|id={$id}",
                    'style' => 'danger'
                ]
            ],

            [
                [
                    'text' => '🏠 منو اصلی',
                    'callback_data' => 'type=admin-home'
                ]
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Text
        |--------------------------------------------------------------------------
        */

        $text = headTitle(" ⚙️ تنظیمات کاربر");


        $text .= "👤 کاربر:\n<code>{$username}</code>\n\n";
        $text .= "ℹ️ راهنما:\n✅ فعال = روشن بودن دسترسی\n❌ غیرفعال = خاموش بودن دسترسی\n\n برای تغییر دسترسی بر روی گزینه مورد نظر گلیگ کنید\n\n";
        $text .= "⚙️ یکی از گزینه‌ها را انتخاب کنید:";

        /*
        |--------------------------------------------------------------------------
        | Send
        |--------------------------------------------------------------------------
        */

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function adminUserIsAdmin($type)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $id = $type['id'] ?? 0;
        $value = (string) ($type['value'] ?? '');
        if (!in_array($value, ['0', '1'], true)) return $this->sendTemporaryMessage('مقدار دسترسی معتبر نیست.');
        $value = (int) $value;

        $user = User::find($id);

        if (!$user) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد');
        }

        if ($user->id == env('SUPERADMIN')) {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'امکان تغییر درسترسی این کاربر رو ندارید.',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            return $this->telegramSdk->answerCallback($data);
        }

        if ($user->id == $this->user->id) {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'امکان تغییر دسترسی خود را ندارید.',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            return $this->telegramSdk->answerCallback($data);
        }

        $user->is_admin = $value;
        $user->save();

        $statusText = $value ? '🟢 فعال شد' : '🔴 غیرفعال شد';

        $text = headTitle("🔔 بروزرسانی دسترسی ادمین");

        $text .= "وضعیت دسترسی شما تغییر کرد:\n";
        $text .= "<b>{$statusText}</b>\n\n";

        $text .= "در صورت نیاز با پشتیبانی تماس بگیرید.";

        $data = [
            'chat_id' => $user->tel_id,
            'text' => trim($text),
            'parse_mode' => 'HTML',
        ];

        $this->method = 'toUser';
        $this->sendMessage($data, 'message');

        $this->method = 'edit';
        $this->adminUserSettings($type);

        $data = [
            'callback_query_id' => $this->callbackId,
            'text' => 'وضعیت کاربر به عنوان مدیر تغییر پیدا کرد',
            'show_alert' => true,
            'cache_time' => 1,
        ];
        return $this->telegramSdk->answerCallback($data);


    }

    protected function adminUserIsSeller($type)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $id = $type['id'] ?? 0;
        $value = (string) ($type['value'] ?? '');
        if (!in_array($value, ['0', '1'], true)) return $this->sendTemporaryMessage('مقدار دسترسی معتبر نیست.');
        $value = (int) $value;

        $user = User::find($id);

        if (!$user) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد');
        }

        if ($user->id == env('SUPERADMIN')) {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'امکان تغییر درسترسی این کاربر رو ندارید.',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            return $this->telegramSdk->answerCallback($data);
        }

        if ($user->id == $this->user->id) {
            $data = [
                'callback_query_id' => $this->callbackId,
                'text' => 'امکان تغییر دسترسی خود را ندارید.',
                'show_alert' => true,
                'cache_time' => 1,
            ];

            return $this->telegramSdk->answerCallback($data);
        }

        $user->is_seller = $value;
        $user->save();

        if ($value) {
            $inbounds = Inbounds::where('status', 1)->get();
            foreach ($inbounds as $inbound) {
                $newSellerInbound = SellerInbound::where('user_id', $user->id)->where('inbound_id', $inbound->id)->first();
                if (is_null($newSellerInbound)) {
                    $sellerInbound = new SellerInbound();
                    $sellerInbound->user_id = $user->id;
                    $sellerInbound->inbound_id = $inbound->id;
                    $sellerInbound->status = $inbound->status;
                    $sellerInbound->save();
                }
            }
        }

        $statusText = $value ? '🟢 فعال شد' : '🔴 غیرفعال شد';

        $text = headTitle('🔔 تغییر دسترسی فروشنده');

        $text .= "وضعیت دسترسی شما تغییر کرد:\n";
        $text .= "<b>{$statusText}</b>\n\n";

        $text .= "در صورت نیاز می‌توانید از پشتیبانی اطلاعات بیشتری دریافت کنید.";

        $data = [
            'chat_id' => $user->tel_id,
            'text' => trim($text),
            'parse_mode' => 'HTML',
        ];

        $this->method = 'toUser';
        $this->sendMessage($data, 'message');

        $this->method = 'edit';
        $this->adminUserSettings($type);

        $data = [
            'callback_query_id' => $this->callbackId,
            'text' => 'وضعیت کاربر به عنوان فروشنده با موفقیت تغییر پیدا کرد',
            'show_alert' => true,
            'cache_time' => 1,
        ];


        return $this->telegramSdk->answerCallback($data);

    }

    protected function adminUserSellerDiscount($type)
    {
        $id = $type['id'];

        $user = $this->user;

        $this->updatePath('adminUserSellerDiscountAmount');

        $telDetail = $user->tel_detail ?? [];

        $telDetail['user-id'] = $id;

        $user->tel_detail = $telDetail;
        $user->save();

        $discount = $telDetail['discount'] ?? 0;

        $text = headTitle("🎯 درصد تخفیف فروشنده");
        $text .= "💰 تخفیف فعلی: <code>{$discount}%</code>\n\n";

        $text .= "✏️ لطفا درصد تخفیفی که می‌خواهید\n";
        $text .= "برای این کاربر به عنوان فروشنده اعمال شود را وارد کنید.\n\n";

        $text .= "⚠️ این تخفیف روی موارد زیر اعمال می‌شود:\n";
        $text .= "• خرید سرویس\n";
        $text .= "• تمدید سرویس\n";
        $text .= "• خرید حجم\n";

        $keyboard = [
            [
                [
                    'text' => '📂 انصراف',
                    'style' => 'danger',
                    'callback_data' => "type=adminUserSettings|id={$id}"
                ],
                [
                    'text' => '🏠 منو اصلی',
                    'callback_data' => 'type=admin-home'
                ]
            ]
        ];

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');

    }

    protected function adminUserSellerDiscountAmount()
    {
        $validate = Validator::make([
            'discount' => $this->text
        ], [
            'discount' => ['required', 'numeric', 'min:0', 'max:100'],
        ], [
            'discount.required' => '❌ لطفا مقدار تخفیف را وارد کنید.',
            'discount.numeric' => '❌ مقدار باید عددی باشد.',
            'discount.min' => '❌ حداقل مقدار 0 است.',
            'discount.max' => '❌ حداکثر مقدار 100 است.',
        ]);

        if ($validate->fails()) {
            return $this->sendTemporaryMessage($validate->errors()->first());
        }

        $user = $this->user;
        $telDetail = $user->tel_detail ?? [];

        $userId = $telDetail['user-id'] ?? null;

        $discount = (float)$this->text;


        if (!$userId) {
            return $this->sendTemporaryMessage('کاربر انتخاب نشده است');
        }

        $targetUser = User::find($userId);

        if (!$targetUser) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد');
        }

        /*
        |--------------------------------------------------------------------------
        | Save discount in tel_detail (correct way)
        |--------------------------------------------------------------------------
        */

        $targetDetail = $targetUser->tel_detail ?? [];
        $targetDetail['discount'] = $discount;

        $targetUser->tel_detail = $targetDetail;
        $targetUser->save();
        $this->updatePath('start');

        /*
        |--------------------------------------------------------------------------
        | Response
        |--------------------------------------------------------------------------
        */

        $text = headTitle(" 🎯 تخفیف فروشنده بروزرسانی شد");
        $text .= "💰 مقدار تخفیف:\n<code>{$discount}%</code>\n\n";
        $text .= "✅ با موفقیت ذخیره شد";

        $keyboard = [
            [
                [
                    'text' => '⚙️ تنظیمات کاربر',
                    'callback_data' => "type=adminUserSettings|id={$userId}"
                ],
                [
                    'text' => '🏠 منو اصلی',
                    'callback_data' => 'type=admin-home'
                ]
            ]
        ];

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];


        return $this->sendMessage($data, 'message');
    }

    protected function adminUserSellerInbounds($type)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $id = (int) ($type['id'] ?? 0);
        $page = max(1, (int) ($type['page'] ?? 1));
        $user = User::find($id);
        if (!$user || (int) $user->is_seller !== 1) return $this->adminPage('اتصال‌های فروشنده', 'ابتدا دسترسی فروشنده را در تنظیمات همین کاربر فعال کنید.', [], "type=adminUserSettings|id={$id}");
        // Old releases stored active membership both with status=1 and with null status.
        $selected = SellerInbound::where('user_id', $id)->where(fn ($q) => $q->where('status', 1)->orWhereNull('status'))->pluck('inbound_id')->all();
        $list = Inbounds::with('panel')->whereHas('panel')->orderByDesc('id')->paginate(10, ['*'], 'page', $page);
        $rows = [];
        foreach ($list as $route) {
            $active = in_array($route->id, $selected);
            $rows[] = [$this->adminButton(($active ? '✅ ' : '❌ ').$route->remark.' · '.$route->panel->name,
                "type=adminSI|id={$id}|i={$route->id}|v=".($active ? 0 : 1)."|page={$page}")];
        }
        if ($pagination = $this->paginationFooterButton($list, $page, "adminUserSellerInbounds|id={$id}")) $rows[] = $pagination;
        return $this->adminPage('اتصال‌های فروشنده (قدیمی)', 'این فهرست داده‌های نسخه قبلی را مدیریت می‌کند. خرید فعلی فروشنده از کاتالوگ عمومی VIP استفاده می‌کند؛ این فهرست محدودیت فروش ایجاد نمی‌کند. کشورها و اتصال‌های قابل فروش از بخش کشورها مدیریت می‌شوند.', $rows, "type=adminUserSettings|id={$id}");
    }

    protected function adminUserSellerChangeInbound($type)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $id = (int) ($type['id'] ?? 0);
        $inboundId = (int) ($type['i'] ?? $type['inbound_id'] ?? 0);
        $seller = User::where('is_seller', 1)->find($id);
        $route = Inbounds::whereHas('panel')->find($inboundId);
        if (!$seller || !$route) return $this->adminPage('اتصال فروشنده', 'فروشنده یا اتصال پیدا نشد.', [], "type=adminUserSettings|id={$id}");
        // Old toggle buttons only reopen the list; new buttons carry an explicit target state.
        if (isset($type['v']) && in_array((string) $type['v'], ['0', '1'], true)) {
            $relation = SellerInbound::firstOrNew(['user_id' => $id, 'inbound_id' => $inboundId]);
            $relation->status = (int) $type['v'] === 1 ? 1 : -1;
            $relation->save();
        }
        return $this->adminUserSellerInbounds(['id' => $id, 'page' => $type['page'] ?? 1]);
    }

    protected function adminToggleUserStatus($type)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        if ((int) ($type['id'] ?? 0) === (int) $this->user->id || (string) ($type['id'] ?? '') === (string) env('SUPERADMIN')) return $this->sendTemporaryMessage('امکان غیرفعال کردن حساب خودتان یا مدیر اصلی وجود ندارد.');
        $id = $type['id'];

        $user = User::find($id);

        if (!$user) {
            return $this->sendTemporaryMessage('کاربر پیدا نشد');
        }

        /*
        |--------------------------------------------------------------------------
        | Toggle Status
        |--------------------------------------------------------------------------
        */

        if ((int)$user->status === 1) {

            $user->status = -1;

            $statusText = '🔴 غیرفعال شد';
            $style = 'danger';

        } else {

            $user->status = 1;

            $statusText = '🟢 فعال شد';
            $style = 'success';
        }

        $user->save();

        /*
        |--------------------------------------------------------------------------
        | Notify User
        |--------------------------------------------------------------------------
        */

        $notifyText = headTitle('🔔 تغییر وضعیت حساب');
        $notifyText .= "وضعیت حساب شما تغییر کرد:\n";
        $notifyText .= "<b>{$statusText}</b>";

        $notifyData = [
            'chat_id' => $user->tel_id,
            'text' => trim($notifyText),
            'parse_mode' => 'HTML',
        ];

        $this->method = 'toUser';
        $this->sendMessage($notifyData, 'message');

        /*
        |--------------------------------------------------------------------------
        | Admin Alert
        |--------------------------------------------------------------------------
        */

        $data = [
            'callback_query_id' => $this->callbackId,
            'text' => "وضعیت کاربر {$statusText}",
            'show_alert' => true,
            'cache_time' => 1,
        ];

        $this->telegramSdk->answerCallback($data);

        /*
        |--------------------------------------------------------------------------
        | Reload User Detail
        |--------------------------------------------------------------------------
        */
        $this->method = 'edit';
        return $this->adminUserDetail([
            'id' => $id
        ]);
    }


    // Start Panels


    // End Panels


    // Start Plans


    // End Plans

    // Start Setting

    protected function adminCustomerLoyalty($type = [])
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        try {
            $data = app(CustomerLoyaltyService::class)->request('settings');
        } catch (\RuntimeException $e) {
            return $this->sendTemporaryMessage($e->getMessage());
        }
        $lines = array_map(fn ($t) => ($t['min'] + $t['strict']).':'.$t['percent'], $data['customer']);
        $this->updatePath('adminCustomerLoyaltySave');
        $text = headTitle('⭐ تخفیف پلکانی کاربران عادی')."مرجع مشترک: سایت | واحد: تومان\n\n".implode("\n", $lines);
        $text .= "\n\nچهار خط به شکل مبلغ:درصد ارسال کنید. خط اول از صفر شروع شود؛ مرزها صعودی و درصدها غیرکاهشی باشند. مرز هر پله متعلق به همان پله است.";
        return $this->sendMessage(['chat_id' => $this->chatId, 'text' => $text, 'parse_mode' => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [[['text' => 'بازگشت', 'callback_data' => 'type=adminSetting']]]])], 'message');
    }

    protected function adminCustomerLoyaltySave()
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $rows = preg_split('/\R/u', trim($this->text));
        $tiers = [];
        if (count($rows) !== 4) return $this->sendTemporaryMessage('دقیقاً چهار خط مبلغ:درصد وارد کنید.');
        foreach ($rows as $row) {
            if (!preg_match('/^\s*(0|[1-9][0-9]{0,11})\s*:\s*(100(?:\.0{1,2})?|[0-9]{1,2}(?:\.[0-9]{1,2})?)\s*$/D', $row, $m)) {
                return $this->sendTemporaryMessage('مبلغ صحیح نامنفی و درصد صفر تا صد وارد کنید.');
            }
            $tiers[] = ['min' => (int) $m[1], 'percent' => (float) $m[2], 'strict' => 0];
        }
        $last = -1; $percent = -1;
        foreach ($tiers as $i => $tier) {
            if (($i === 0 && $tier['min'] !== 0) || $tier['min'] <= $last || $tier['percent'] < $percent) {
                return $this->sendTemporaryMessage('پله پایه از صفر؛ مرزها صعودی و درصدها غیرکاهشی باشند.');
            }
            $last = $tier['min']; $percent = $tier['percent'];
        }
        try {
            app(CustomerLoyaltyService::class)->request('settings', ['customer' => $tiers]);
        } catch (\RuntimeException $e) {
            return $this->sendTemporaryMessage($e->getMessage());
        }
        $this->updatePath('adminSetting');
        return $this->sendTemporaryMessage('تنظیمات مشترک سایت و ربات ذخیره شد.');
    }

    protected function adminCustomerDiscount($type = [])
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $target = User::find((int) ($type['id'] ?? 0));
        if (!$target || (int) $target->is_seller === 1) return $this->sendTemporaryMessage('این بخش فقط برای کاربر عادی است.');
        try {
            $profile = app(CustomerLoyaltyService::class)->profile($target);
        } catch (\RuntimeException $e) {
            return $this->sendTemporaryMessage($e->getMessage());
        }
        $detail = $this->user->tel_detail ?? [];
        $detail['customer-discount-user-id'] = $target->id;
        $this->user->tel_detail = $detail;
        $this->user->save();
        $this->updatePath('adminCustomerDiscountSave');
        $value = ($profile['manual_value'] ?? '') === '' ? 'خالی (پلکانی)' : $profile['manual_value'].'٪';
        return $this->sendMessage(['chat_id' => $this->chatId,
            'parse_mode' => 'HTML',
            'text' => headTitle('🎁 تخفیف ثابت حساب')."مقدار فعلی: {$value}\nدرصد صفر تا صد را ارسال کنید. صفر یعنی بدون تخفیف. برای خالی‌کردن و بازگشت به پلکان، دکمه زیر را بزنید.",
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => 'پاک‌کردن تخفیف ثابت', 'callback_data' => 'type=adminCustomerDiscountClear|id='.$target->id]],
                [['text' => 'بازگشت', 'callback_data' => 'type=adminUserDetail|id='.$target->id]],
            ]])], 'message');
    }

    protected function adminCustomerDiscountSave($type = null)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $clear = ($type['type'] ?? '') === 'adminCustomerDiscountClear';
        $target = User::find((int) ($clear ? ($type['id'] ?? 0) : ($this->user->tel_detail['customer-discount-user-id'] ?? 0)));
        if (!$target || (int) $target->is_seller === 1) return $this->sendTemporaryMessage('کاربر عادی پیدا نشد.');
        $value = $clear ? '' : trim($this->text);
        if (!$clear && !preg_match('/^(100(?:\.0{1,2})?|[0-9]{1,2}(?:\.[0-9]{1,2})?)$/D', $value)) {
            return $this->sendTemporaryMessage('درصد صفر تا صد با حداکثر دو رقم اعشار وارد کنید.');
        }
        try {
            app(CustomerLoyaltyService::class)->request('override', ['tel_id' => (string) $target->tel_id, 'value' => $value]);
        } catch (\RuntimeException $e) {
            return $this->sendTemporaryMessage($e->getMessage());
        }
        $this->updatePath('adminUserDetail');
        return $this->sendTemporaryMessage('تخفیف ثابت حساب ذخیره شد.');
    }


    //Country


    // Admin Service


    // Extra Bandwidth


    // Inbounds


    protected function adminMessage($data)
    {
        return $this->adminPage('پیام‌های همگانی', 'ارسال پیام همگانی در سورس فعلی پیاده‌سازی نشده است. تنظیم متن خوش‌آمدگویی و راهنمای رسید از بخش متن‌های ربات در دسترس است.', [[$this->adminButton('متن‌های ربات', 'type=adminS|g=texts')]]);
    }

    // Orders
    protected function adminOrdersList($data)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $page = $data['page'] ?? 1;
        $filter = $data['filter'] ?? null;
        $search = $data['search'] ?? null;
        $userId = $data['userId'] ?? null;
        $lifecycle = app(OrderLifecycleService::class);
        $lifecycle->reconcileTimeStatuses($userId ? (int) $userId : null);

        $query = Orders::botManaged();

        /*
        |--------------------------------------------------------------------------
        | Search
        |--------------------------------------------------------------------------
        */
        if (is_null($userId)) {
            if (!empty($search)) {
                $query->where(function ($q) use ($search) {

                    if (is_numeric($search)) {
                        $q->where('id', (int)$search);
                    }

                    $q->orWhere('uid', 'LIKE', "%{$search}%")
                        ->orWhere('remark', 'LIKE', "%{$search}%")
                        ->orWhereIn('user_id', function ($userQuery) use ($search) {
                            $userQuery->select('id')
                                ->from('users')
                                ->where('username', 'LIKE', "%{$search}%")
                                ->orWhere('first_name', 'LIKE', "%{$search}%")
                                ->orWhere('last_name', 'LIKE', "%{$search}%");
                        });
                });
            }
        } else {
            $query->where('user_id', $userId);
        }


        if (!empty($filter)) {
            $query->where('status', $filter);
        }

        $orders = $lifecycle->orderByStatus($query)
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'page', $page);
        $orderCountries = app(OrderCountryResolver::class)->resolve($orders->items());

        $text = headTitle("👥 لیست سفارشات");
        $text .= "🔎 جستجو بر اساس:
• آیدی سفارش
• نام کاربری
• ریمارک

📌 برای مشاهده جزئیات،
روی سفارش موردنظر کلیک کنید.
";

        if ($filter) {
            $text .= "📌 فیلتر فعال: <code>{$filter}</code>\n\n";
        }

        if ($search) {
            $text .= "🔍 جستجوی فعال: <code>{$search}</code>\n\n";
        }

        $keyboard = [];
        $row = [];

        /*
        |--------------------------------------------------------------------------
        | Order Buttons
        |--------------------------------------------------------------------------
        */

        foreach ($orders as $order) {

            $status = $lifecycle->statusMeta($order);
            $btnText = "{$status['icon']} #{$order->id} ".($orderCountries[$order->id] ?? '');
            $row[] = [
                'text' => $btnText,
                'callback_data' => "type=adminOrderSingle|id={$order->id}|search=$search|userId=$userId"
            ];
            // دو ستونه
            if (count($row) == 2) {
                $keyboard[] = $row;
                $row = [];
            }
        }

        // باقی مانده
        if (!empty($row)) {
            $keyboard[] = $row;
        }

        if ($orders->isEmpty()) {
            $keyboard[] = [
                [
                    'text' => 'سفارشی یافت نشد',
                    'callback_data' => 'ignore'
                ]
            ];
        }

        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        $pagination = [];

        $callbackBase = "type=adminOrdersList|search={$search}|userId={$userId}";

        if (!empty($filter)) {
            $callbackBase .= '|filter=' . $filter;
        }

        if (!empty($search)) {
            $callbackBase .= '|search=' . $search;
        }

        $pagination = $this->paginationFooterButton(
            $orders,
            $page,
            $callbackBase
        );

        if (!empty($pagination)) {
            $keyboard[] = $pagination;
        }


        /*
        |--------------------------------------------------------------------------
        | Filter Buttons
        |--------------------------------------------------------------------------
        */
        $keyboard[] = [
            [
                'text' => '🔍 جستجو',
                'callback_data' => 'type=adminOrderSearch'
            ],
        ];

        /*
        |--------------------------------------------------------------------------
        | Home Button
        |--------------------------------------------------------------------------
        */

        if (!is_null($userId)) {
            $keyboard[] = $this->adminFooterButtons("type=adminUserDetail|id=$userId");
        } else {
            $keyboard[] = $this->adminFooterButtons('type=admin-home');
        }

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];

        return $this->sendMessage($data, 'message');
    }

    protected function adminOrderSearch($type)
    {
        $text = headTitle("👥جستجو سفارشات");
        $text .= "🔎 جستجو بر اساس:
• آیدی سفارش
• نام کاربری
• ریمارک

📌 برای مشاهده جزئیات،
روی کاربر موردنظر کلیک کنید.
";

        $keyboard[] = $this->adminFooterButtons('type=adminOrderList');

        $data = [
            'chat_id' => $this->chatId,
            'text' => trim($text),
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => $keyboard
            ]),
        ];
        $this->updatePath('adminOrdersList');

        return $this->sendMessage($data, 'message');
    }

    protected function adminOrderSingle($data)
    {
        if (!$this->isAdmin) {
            return $this->denyAdminAccess();
        }

        $id = $data['id'] ?? null;
        $userId = $data['userId'] ?? null;
        $search = $data['search'] ?? null;
        if (!$id) {
            return $this->telegramSdk->sendMessage([
                'chat_id' => $this->chatId,
                'text' => headTitle('❌ بررسی سفارش')."سفارش نامعتبر است.\nلطفا دوباره از بخش «سرویس های من» سفارش خود را انتخاب کنید.",
                'parse_mode' => 'HTML',
            ]);
        }

        $order = Orders::botManaged()->where('id', $id)
            ->first();
        if (is_null($order)) {
            return $this->telegramSdk->sendMessage([
                'chat_id' => $this->chatId,
                'text' => headTitle('🚫 بررسی سفارش')."سفارش یافت نشد.\nاین سفارش وجود ندارد یا متعلق به حساب شما نیست.",
                'parse_mode' => 'HTML',
            ]);
        }

        $targetUser = User::find($order->user_id);
        $userId = $order->user_id;
        $lifecycle = app(OrderLifecycleService::class);
        $lifecycle->refreshTimeStatus($order);

        $detail = is_array($order->detail)
            ? $order->detail
            : json_decode($order->detail, true);

        $buttons = [];
        if (Panels::whereKey($order->panel_id)->where('system_type', 'pasarguard')->exists()) {
            $buttons[] = [['text' => '🌍 تغییر کشور', 'callback_data' => "type=adminOC|id={$order->id}"]];
        }


        $buttons[] = [
            [
                'text' => '✏️ تغییر نام',
                'callback_data' => "type=clientChangeConfigName|id={$order->id}",
            ],
            [
                'text' => '🔗 تغییر کد',
                'callback_data' => "type=clientChangeConfigUid|id={$order->id}",
            ],
        ];

        $buttons[] = [
            [
                'text' => '➕ تغییر حجم',
                'callback_data' => "type=adminOrderChangeBw|id={$order->id}",
            ],
            [
                'text' => '🔄 تغییر زمان',
                'callback_data' => "type=adminOrderChangeTime|id={$order->id}",
            ],
        ];

        $buttons[] = [
            [
                'text' => '📚 تغییر وضعیت',
                'callback_data' => "type=clientGuides|id={$order->id}",
            ],
        ];

        $buttons[] = [
            [
                'text' => 'نمایش کد',
                'callback_data' => "type=adminOrderShowCode|id={$order->id}",
            ],
            [
                'text' => '📋 لیست تراکنش‌ها',
                'callback_data' => "type=adminOrderTransactions|id={$order->id}",
            ],
        ];

        $buttons[] = [

            [
                'text' => '🏠 منو اصلی',
                'callback_data' => 'type=admin-home',
            ],
            [
                'text' => '🔙 بازگشت',
                'callback_data' => "type=adminOrdersList|search=$search|userId=$userId",
            ],
        ];

        if ($lifecycle->shouldSkipProviderRefresh($order)) {
            $configDetail = ['status' => false];
        } else {
            try {
                $configDetail = getConfigDetail($order);
            } catch (\Throwable $exception) {
                Log::warning('Could not load live admin order details', [
                    'order_id' => $order->id,
                    'message' => $exception->getMessage(),
                ]);
                $configDetail = ['status' => false];
            }
        }

        if ($configDetail['status'] ?? false) {
            $lifecycle->applyConfigDetail($order, $configDetail);
            $totalGb = $configDetail['data']['totalGb'];
            $totalUsed = $configDetail['data']['totalUsed'];
            $left = $configDetail['data']['left'];
            $code = $configDetail['data']['code'];
        } else {
            $cached = is_array($detail['lifecycle'] ?? null) ? $detail['lifecycle'] : [];
            $totalGb = $cached['total_gb'] ?? 'نامشخص';
            $totalUsed = $cached['used_gb'] ?? 'نامشخص';
            $left = $cached['left_gb'] ?? 'نامشخص';
            $code = $detail['code'] ?? null;
        }


//        $configCodeRaw = $code ?? '-';
//        $subUrl = rtrim($panel->sub_address, '/') . $order->sub_id;
//        $configCode = htmlspecialchars($configCodeRaw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
//        $subUrlSafe = htmlspecialchars($subUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $message = headTitle("📄 جزئیات سفارش #{$order->id}");
        $status = $lifecycle->statusMeta($order->fresh());
        $expireTime = $lifecycle->expiryLabel($order->fresh());
        $countryLabel = app(OrderCountryResolver::class)->resolve([$order])[$order->id];
        $message .= '<b>کشور:</b> '.htmlspecialchars($countryLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')."\n";
        $message .= "<b>وضعیت:</b> {$status['icon']} {$status['label']}\n";
        $message .= "<b>ریمارک:</b> {$order->remark}\n";
        $message .= "<b>حجم کل:</b> {$totalGb} گیگ\n";
        $message .= "<b>حجم مصرف شده:</b> {$totalUsed} گیگ\n";
        $message .= "<b>حجم باقی مانده:</b> {$left} گیگ\n";
        $message .= "<b>زمان پایان:</b> {$expireTime}\n\n";

        $message .= "<b>✅اطلاعات کاربر</b>\n\n";
        $message .= "<b>نام کاربری:</b> " . ($targetUser?->username ?? 'نامشخص') . "\n";
        $message .= "<b>آیدی تلگرام:</b> " . ($targetUser?->tel_id ?? 'نامشخص') . "\n";

        $data = [
            'chat_id' => $this->chatId,
            'message_id' => $this->messageId,
            'text' => $message,
            'reply_markup' => json_encode([
                'inline_keyboard' => $buttons,
            ]),
            'parse_mode' => 'HTML',
        ];
        return $this->sendMessage($data, 'message');
    }

    protected function adminOrderChangeBw($data)
    {
        $id = $data['id'] ?? null;
        $order = Orders::botManaged()->find($id);

        $user = $this->user;
        $telDetail = $user->tel_detail;
        $telDetail['order-bw'] = $order->id;
        $user->tel_detail = $telDetail;
        $user->save();

        $data = getConfigDetail($order);

        if ($data['status']) {
            $totalGb = $data['data']['totalGb'];
            $totalUsed = $data['data']['totalUsed'];
            $left = $data['data']['left'];
        } else {
            return $this->sendTemporaryMessage($data['msg']);
        }

        $this->updatePath('adminOrderChangeBwSubmit');

        $message = headTitle('💾 تغییر حجم سرویس');
        $message .= "<b>حجم کل:</b> {$totalGb}\n";
        $message .= "<b>حجم مصرف شده:</b> {$totalUsed}\n";
        $message .= "<b>حجم باقی مانده:</b> {$left}\n";

        $data = [
            'chat_id' => $this->chatId,
            'message_id' => $this->messageId,
            'text' => $message,
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [
                        [
                            'text' => '📄 جزئیات سفارش',
                            'callback_data' => "type=adminOrderSingle|id={$order->id}",
                        ]
                    ]
                ]
            ]),
            'parse_mode' => 'HTML',
        ];
        return $this->sendMessage($data, 'message');

    }

    protected function adminOrderChangeBwSubmit($data)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $text = filter_var($data['text'] ?? '', FILTER_VALIDATE_INT);
        if ($text === false || $text === 0 || abs($text) > 1000000) return $this->sendTemporaryMessage('مقدار حجم باید یک عدد صحیح غیرصفر در بازه مجاز باشد.');
        $user = $this->user;
        $order = Orders::botManaged()->find($user->tel_detail['order-bw'] ?? 0);
        $panel = $order ? Panels::find($order->panel_id) : null;
        if (!$order || !$panel) return $this->sendTemporaryMessage('سفارش یا پنل پیدا نشد؛ سفارش را دوباره باز کنید.');

        $data = getConfigDetail($order);

        if ($data['status'] ?? false) {
            $totalGb = $data['data']['totalGb'];
            $totalUsed = $data['data']['totalUsed'];
            $left = $data['data']['left'];
        } else {
            return $this->sendTemporaryMessage($data['msg'] ?? 'دریافت اطلاعات سرویس انجام نشد.');
        }


        if ($text >= 0) {
            $totalGb = $totalGb + $text;
            $txtType = ' عملیات افزایش حجم';
        } else {
            $value = str_replace('-', '', $text);
            $totalGb = $totalGb - $value;
            $txtType = ' عملیات کاهش حجم';
        }

        if ($totalGb <= 0 || $totalGb < $totalUsed) return $this->sendTemporaryMessage('حجم نهایی باید مثبت و کمتر از حجم مصرف‌شده نباشد.');

        if ($panel->system_type == 'pasarguard') {
            $pasarGuard = new PasarGuard([
                'url' => $panel->url,
                'username' => $panel->username,
                'password' => $panel->password,
                'id' => $panel->id,
            ]);
            if (!$pasarGuard->checkConnection()) {
                return $this->sendTemporaryMessage('اتصال به پنل برقرار نشد؛ تغییری ارسال نشد.');
            }
            $result = $pasarGuard->getUserById($order->uid);
            if (!is_array($result) || empty($result['id']) || ($result['status'] ?? false) === false) return $this->sendTemporaryMessage('اطلاعات سرویس از پنل دریافت نشد؛ تغییری ارسال نشد.');
            $data = ['data_limit' => gbToByte($totalGb)];
            $this->updatePath('start');
            $result = $pasarGuard->updateUserById($order->uid, $data);

            if (is_array($result) && !empty($result['id']) && ($result['status'] ?? false) !== false) {
                $caption = "$txtType با موفقیت انجام شد.";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => headTitle('💾 نتیجهٔ تغییر حجم').$caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=adminOrderSingle|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');

            } else {
                $caption = "پاسخ موفقیت از پنل دریافت نشد؛ پیش از اقدام مجدد، وضعیت سرویس را در پنل بررسی کنید.";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => headTitle('💾 نتیجهٔ تغییر حجم').$caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=adminOrderSingle|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');
            }


        } else {
            $loginData = [
                'username' => $panel->username,
                'password' => $panel->password,
                'url' => $panel->url,
            ];
            $session = loginToSanaie($loginData);
            if (empty($session['session'])) return $this->sendTemporaryMessage('اتصال پنل برقرار نشد.');

            $clientRequestData = [
                'sessionCookie' => $session['session'],
                'serverUrl' => $panel->url,
                'uuid' => $order->uid,
            ];

            $clientResponse = getClient($clientRequestData);
            $clientData = $clientResponse['obj'][0] ?? null;
            if (!is_array($clientData)) return $this->sendTemporaryMessage('اطلاعات سرویس دریافت نشد.');
            $band = gbToByte($totalGb);


            $expiryTimestamp = $clientData['expiryTime'];
            $result = [
                'serverUrl' => $panel->url,
                'sessionCookie' => $session['session'],
                'inboundId' => $clientData['inboundId'],
                'uuid' => $order->uid,
                'email' => $clientData['email'],
                'expiryTimestamp' => $expiryTimestamp,
                'limitIp' => 0,
                'subId' => $clientData['subId'],
                'totalGB' => $band,
            ];

            $this->updatePath('start');
            $result = updateClient($result);
            if ($result['success'] ?? false) {
                $caption = "$txtType با موفقیت انجام شد.";
                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => headTitle('💾 نتیجهٔ تغییر حجم').$caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=adminOrderSingle|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');
            } else {
                $caption = "پاسخ موفقیت از پنل دریافت نشد؛ پیش از اقدام مجدد، وضعیت سرویس را در پنل بررسی کنید.";
                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => headTitle('💾 نتیجهٔ تغییر حجم').$caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=adminOrderSingle|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');
            }
        }
    }

    protected function adminOrderChangeTime($data)
    {
        $id = $data['id'] ?? null;

        $order = Orders::botManaged()->find($id);

        if (!$order) {
            return $this->sendTemporaryMessage('سفارش مورد نظر یافت نشد.');
        }

        $jdf = new Jdf();

        $user = $this->user;
        $telDetail = $user->tel_detail ?? [];
        $telDetail['order-time'] = $order->id;
        $user->tel_detail = $telDetail;
        $user->save();

        $configDetail = getConfigDetail($order);

        if (!($configDetail['status'] ?? false)) {
            return $this->sendTemporaryMessage($configDetail['msg'] ?? 'دریافت اطلاعات سرویس با خطا مواجه شد.');
        }

        $expire = !empty($configDetail['data']['code'])
            ? ($configDetail['data']['expire'] ?? null)
            : $order->expire_at;

        $expireTime = $expire
            ? $jdf->jdate('H:i:s d-m-Y', strtotime($expire))
            : 'نامشخص';

        $this->updatePath('adminOrderChangeTimeSubmit');

        $message = headTitle('⏳ تغییر زمان سرویس');
        $message .= "📦 <b>شماره سفارش:</b> <code>{$order->id}</code>\n";
        $message .= "📅 <b>تاریخ اتمام فعلی:</b> <code>{$expireTime}</code>\n\n";
        $message .= "برای تغییر زمان سرویس، تعداد روز مورد نظر را ارسال کنید.\n\n";
        $message .= "✅ <b>افزایش زمان:</b>\n";
        $message .= "مثلا <code>10</code> یعنی ۱۰ روز به سرویس اضافه شود.\n\n";
        $message .= "➖ <b>کاهش زمان:</b>\n";
        $message .= "مثلا <code>-10</code> یعنی ۱۰ روز از سرویس کم شود.\n\n";
        $message .= "لطفا فقط عدد را ارسال کنید.";

        $this->updatePath('adminOrderChangeTimeSubmit');
        return $this->sendMessage([
            'chat_id' => $this->chatId,
            'message_id' => $this->messageId,
            'text' => $message,
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [
                        [
                            'text' => '📄 جزئیات سفارش',
                            'callback_data' => "type=adminOrderSingle|id={$order->id}",
                        ],
                    ],
                ],
            ]),
        ], 'message');
    }

    protected function adminOrderChangeTimeSubmit($data)
    {
        if (!$this->isAdmin) return $this->denyAdminAccess();
        $text = filter_var($data['text'] ?? '', FILTER_VALIDATE_INT);
        if ($text === false || $text === 0 || abs($text) > 3650) return $this->sendTemporaryMessage('مقدار روز باید یک عدد صحیح غیرصفر در بازه مجاز باشد.');
        $user = $this->user;
        $order = Orders::botManaged()->find($user->tel_detail['order-time'] ?? 0);
        $panel = $order ? Panels::find($order->panel_id) : null;
        if (!$order || !$panel) return $this->sendTemporaryMessage('سفارش یا پنل پیدا نشد؛ سفارش را دوباره باز کنید.');

        $data = getConfigDetail($order);


        if ($data['status'] ?? false) {
            $totalGb = $data['data']['totalGb'];
            $expire = $data['data']['expire'];

        } else {
            return $this->sendTemporaryMessage($data['msg'] ?? 'دریافت اطلاعات سرویس انجام نشد.');
        }


        if (!$expire) return $this->sendTemporaryMessage('سرویس تاریخ انقضای مشخص ندارد؛ تاریخ باید از پنل تعیین شود.');
        $expire = Carbon::parse($expire);
        if ($text >= 0) {
            $expire->addDays((int)$text);
            $txtType = 'عملیات افزایش زمان';
        } else {
            $expire->subDays(abs((int)$text));
            $txtType = 'عملیات کاهش زمان';
        }

        if ($panel->system_type == 'pasarguard') {
            $pasarGuard = new PasarGuard([
                'url' => $panel->url,
                'username' => $panel->username,
                'password' => $panel->password,
                'id' => $panel->id,
            ]);
            if (!$pasarGuard->checkConnection()) {
                return $this->sendTemporaryMessage('اتصال به پنل برقرار نشد؛ تغییری ارسال نشد.');
            }
            $data = ['expire' => $expire->toIso8601String()];
            $this->updatePath('start');
            $result = $pasarGuard->updateUserById($order->uid, $data);

            if (is_array($result) && !empty($result['id']) && ($result['status'] ?? false) !== false) {
                $order->expire_at = $expire; $order->save();
                $caption = "$txtType با موفقیت انجام شد.";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => headTitle('⏳ نتیجهٔ تغییر زمان').$caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=adminOrderSingle|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');

            } else {
                $caption = "پاسخ موفقیت از پنل دریافت نشد؛ پیش از اقدام مجدد، وضعیت سرویس را در پنل بررسی کنید.";

                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => headTitle('⏳ نتیجهٔ تغییر زمان').$caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=adminOrderSingle|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');
            }


        } else {
            $loginData = [
                'username' => $panel->username,
                'password' => $panel->password,
                'url' => $panel->url,
            ];
            $session = loginToSanaie($loginData);
            if (empty($session['session'])) return $this->sendTemporaryMessage('اتصال پنل برقرار نشد.');

            $clientRequestData = [
                'sessionCookie' => $session['session'],
                'serverUrl' => $panel->url,
                'uuid' => $order->uid,
            ];

            $clientResponse = getClient($clientRequestData);
            $clientData = $clientResponse['obj'][0] ?? null;
            if (!is_array($clientData)) return $this->sendTemporaryMessage('اطلاعات سرویس دریافت نشد.');
            $band = gbToByte($totalGb);


            $expiryTimestamp = $expire->timestamp * 1000;
            $result = [
                'serverUrl' => $panel->url,
                'sessionCookie' => $session['session'],
                'inboundId' => $clientData['inboundId'],
                'uuid' => $order->uid,
                'email' => $clientData['email'],
                'expiryTimestamp' => $expiryTimestamp,
                'limitIp' => 0,
                'subId' => $clientData['subId'],
                'totalGB' => $band,
            ];

            $this->updatePath('start');
            $result = updateClient($result);
            if ($result['success'] ?? false) {
                $order->expire_at = $expire; $order->save();
                $caption = "$txtType با موفقیت انجام شد.";
                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => headTitle('⏳ نتیجهٔ تغییر زمان').$caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=adminOrderSingle|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');
            } else {
                $caption = "پاسخ موفقیت از پنل دریافت نشد؛ پیش از اقدام مجدد، وضعیت سرویس را در پنل بررسی کنید.";
                $this->method = 'toUser';
                $this->sendMessage([
                    'chat_id' => $this->chatId,
                    'text' => headTitle('⏳ نتیجهٔ تغییر زمان').$caption,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                [
                                    'text' => '📄 جزئیات سفارش',
                                    'callback_data' => "type=adminOrderSingle|id={$order->id}",
                                ]
                            ]
                        ]
                    ]),
                ], 'message');
            }
        }
    }

    protected function adminOrderShowCode($data)
    {
        $id = $data['id'];

        $order = Orders::botManaged()->find($id);
        $panel = Panels::find($order->panel_id);
        $data = getConfigDetail($order);
        if ($data['status']) {
            $code = $data['data']['code'];
        } else {
            return $this->sendTemporaryMessage($data['msg']);
        }

        $configCodeRaw = $code ?? '-';
        $subUrl = rtrim($panel->sub_address, '/') . $order->sub_id;
        $configCode = htmlspecialchars($configCodeRaw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $subUrlSafe = htmlspecialchars($subUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $message = headTitle("📄 جزئیات سفارش #{$order->id}");
        $message .= "<b>کد کانفیگ:</b>
        <code>$configCode</code> \n";
        $message .= "<b>لینک ساب:</b>
         <code>$subUrlSafe</code> \n\n";

        $data = [
            'chat_id' => $this->chatId,
            'message_id' => $this->messageId,
            'text' => $message,
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [
                        [
                            'text' => '📄 جزئیات سفارش',
                            'callback_data' => "type=adminOrderSingle|id={$order->id}",
                        ]
                    ]
                ]
            ]),
            'parse_mode' => 'HTML',
        ];
        return $this->sendMessage($data, 'message');
    }


    public function ipsvp()
    {
        $update = $this->telData;

        $callbackData = data_get($update, 'callback_query.data');

        try {
            $wordpressWebhookUrl = app(\App\Services\WpSyncService::class)->wpBaseUrl() . '/wp-json/ipsvp/v1/telegram/yUYdlWxRO0B6UiKNTPRt0yDP';

            $response = Http::timeout(15)
                ->acceptJson()
                ->asJson()
                ->post($wordpressWebhookUrl, $update);

            if (!$response->successful()) {
                Log::error('IP Sabet WP webhook failed', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'data' => $callbackData,
                ]);
                return $this->telegramSdk->answerCallback([
                    'callback_query_id' => $this->callbackId,
                    'text' => 'خطا در ارتباط با سایت. لطفا از پنل ادمین بررسی کنید.',
                    'show_alert' => true,
                    'cache_time' => 1,
                ]);
            }

            return response()->json(['ok' => true]);

        } catch (\Throwable $e) {
            Log::error('IP Sabet WP webhook exception', [
                'message' => $e->getMessage(),
                'data' => $callbackData,
            ]);

            return $this->telegramSdk->answerCallback([
                'callback_query_id' => $this->callbackId,
                'text' => 'خطا در پردازش درخواست.',
                'show_alert' => true,
                'cache_time' => 1,
            ]);

            return response()->json(['ok' => true]);
        }


    }
    /**
     * Admin Area
     */
    // Default Values
}
