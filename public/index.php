<?php

declare(strict_types=1);

use CustomerSuite\BusinessError;
use CustomerSuite\BatchJobs;
use CustomerSuite\Database;
use CustomerSuite\Evidence;
use CustomerSuite\Input;
use CustomerSuite\Operations;
use CustomerSuite\Outreach;
use CustomerSuite\Queries;
use CustomerSuite\RenewalFollowupRules;
use CustomerSuite\RenewalFollowups;
use CustomerSuite\SubscriptionRenewals;
use CustomerSuite\SubscriptionTerms;
use CustomerSuite\WebResponse;
use CustomerSuite\WebSession;
use CustomerSuite\Workbench;

$path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
if ($path === '/renewal-followups/mail-reply' || preg_match('#^/subscriptions/[1-9][0-9]*/usage-events$#D', $path)) {
    require __DIR__.'/api.php';
    return;
}

require dirname(__DIR__) . '/src/bootstrap.php';

WebResponse::headers();
header('Content-Type: text/html; charset=UTF-8');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$actor = null;
$session = null;
$error = null;
$receipt = null;
$chosen = null;
$company = null;
$section = null;
$result = null;
$companies = [];
$links = [];
$viewer = null;
$view = 'home';
$query = $_GET;
$workbench = null;
try {
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST');
        throw new BusinessError('该请求方法不可用。', 405);
    }
    $db = Database::connect();
    $session = new WebSession($db);
    $actor = $session->actor();
    $workbench = new Workbench($db);
    if ($actor !== null) {
        $viewer = $actor->user();
        $companies = $actor->companies();
        $scope = $query['company'] ?? null;
        $chosen = $scope === null ? ($companies[0]['id'] ?? null) : Input::id($scope, '公司编号');
        $company = $chosen === null ? null : $actor->company($chosen);
        $links = $workbench->navigation($actor, $chosen, (bool) $viewer['is_admin']);
        $view = Input::key($query['view'] ?? 'home', '页面', 32);
        if ($view !== 'home' && !isset($links[$view])) {
            throw new BusinessError('此页面不在当前公司授权范围内。', 404);
        }
    }
    if ($method === 'POST') {
        $session->verify($_POST['csrf'] ?? null);
        $action = Input::key($_POST['action'] ?? null, '操作', 64);
        if ($action === 'login') {
            $session->login($_POST['email'] ?? null, $_POST['password'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '');
            WebResponse::redirect();
        }
        if ($action === 'logout') {
            $session->logout();
            WebResponse::redirect();
        }
        if ($actor === null) {
            throw new BusinessError('请先登录。', 401);
        }
        $fields = $_POST['data'] ?? [];
        if (!is_array($fields)) {
            throw new BusinessError('表单格式无效。');
        }
        if ($action === 'handover.accept' && isset($_FILES['evidence_upload'])) {
            $fields = array_replace($fields, Evidence::uploaded($_FILES['evidence_upload']));
        }
        if ($action==='repair.message' && ($_FILES['photo']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) {
            $fields=array_replace($fields,Evidence::uploaded($_FILES['photo']));
        }
        if ($action==='field.submit') {$fields['parts']??=[];}
        if ($action==='billing.import-payments') {
            $file = $_FILES['payments'] ?? [];
            if (($file['error'] ?? null)!==UPLOAD_ERR_OK || ($file['size'] ?? 0)>262144 || !is_uploaded_file($file['tmp_name'])) {
                throw new BusinessError('请选择 256 KiB 以内的付款回执文件。');
            }
            $fields['csv'] = file_get_contents($file['tmp_name'],false,null,0,262145);
        }
        $back = $chosen === null ? [] : ['company' => $chosen];
        if (str_starts_with($action, 'admin.')) {
            $result = $workbench->administrative($actor, $action, $fields);
            $_SESSION['flash'] = ['result' => $result, 'replayed' => false];
        } else {
            if ($chosen === null) {
                throw new BusinessError('请先选择公司。');
            }
            $_SESSION['flash'] = (new Operations($db))->execute($actor, $chosen, $action,
                Input::key($_POST['request_key'] ?? null, '请求标识', 128), $fields);
            $_SESSION['flash']['action'] = $action;
        }
        $back['view'] = $view;
        if ($action==='portal.repair') {$back['id']=$_SESSION['flash']['result']['id'];}
        foreach (['id', 'state', 'queue', 'revision', 'date', 'statement', 'month', 'before', 'renewal_case', 'renewal_before', 'related_before', 'followup_after'] as $parameter) {
            if (isset($query[$parameter]) && is_scalar($query[$parameter])) {
                $back[$parameter] = (string) $query[$parameter];
            }
        }
        if ($action === 'followup.rule-save' || $action === 'followup.rule-decide') {
            $back['rule'] = $_SESSION['flash']['result']['code'];
        }
        if ($view === 'leads') {
            foreach (['source', 'owner', 'cursor'] as $parameter) {
                if (isset($query[$parameter]) && is_string($query[$parameter]) && $query[$parameter] !== '') {
                    $back[$parameter] = $query[$parameter];
                }
            }
        }
        if ($action === 'batch.create') {
            $back = ['company' => $chosen, 'view' => 'batches', 'id' => $_SESSION['flash']['result']['id']];
        }
        if ($action === 'subscription.open') {
            $back = ['company'=>$chosen,'view'=>'subscriptions','id'=>$_SESSION['flash']['result']['subscription_id']];
        }
        if ($action === 'subscription.open-preview') {
            WebResponse::redirect(['company'=>$chosen,'view'=>'subscriptions'], 'subscription-opening');
        }
        if ($view === 'subscriptions' && isset($_SESSION['flash']['result']['statement_id'])) {
            $back['id'] = $_SESSION['flash']['result']['subscription_id'];
            $back['statement'] = $_SESSION['flash']['result']['statement_id'];
            if (in_array($action, ['billing.draft', 'billing.lock'], true)) {
                WebResponse::redirect($back, 'subscription-bill');
            }
            if (in_array($action, ['dispute.raise', 'dispute.decide'], true)) {
                WebResponse::redirect($back, 'billing-dispute-' . $_SESSION['flash']['result']['dispute_id']);
            }
        }
        if ($action === 'usage.review') {
            foreach (['disposition','usage_day','usage_source','usage_event','usage_before_at','usage_before_id','receipt_source','receipt_event','receipt_before'] as $parameter) {
                if (isset($query[$parameter]) && is_string($query[$parameter])) {
                    $back[$parameter] = $query[$parameter];
                }
            }
            if (isset($back['receipt_source'],$back['receipt_event'])) {
                WebResponse::redirect($back, 'usage-event-result');
            }
        }
        WebResponse::redirect($back);
    }
    if ($actor !== null) {
        $receipt = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        if ($view === 'settings') {
            $result = $workbench->settings($actor);
        } elseif ($view !== 'home') {
            $section = Workbench::NAVIGATION[$view];
            if ($view==='field-service') {
                $result=(new CustomerSuite\FieldWorkbench($db))->page($actor,$chosen,$query);
            } elseif ($view === 'retention') {
                $renewals = new SubscriptionRenewals($db);
                $month = Input::text($query['month'] ?? gmdate('Y-m'), '最后服务月', 7);
                SubscriptionTerms::month($month);
                $before = isset($query['before']) ? Input::id($query['before']) : null;
                $result = isset($query['id'])
                    ? ['month' => $month, 'case' => $renewals->workbenchCase($actor, $chosen, Input::id($query['id']),
                        isset($query['related_before']) ? Input::id($query['related_before']) : PHP_INT_MAX,
                        isset($query['followup_after']) ? Input::id($query['followup_after']) : 0)]
                    : $renewals->board($actor, $chosen, $month, $before ?? PHP_INT_MAX, true);
                $result['before'] = $before;
                if (!isset($result['case']) && $actor->has($chosen, 'manager')) {
                    $rules = new RenewalFollowupRules($db);
                    $result['followup_rules'] = $rules->list($actor, $chosen);
                    $result['followup_selected'] = isset($query['rule']) ? Input::key($query['rule'], '规则编码', 64) : null;
                    if ($result['followup_selected'] !== null && isset($query['rule_revision'])) {
                        $result['followup_preview'] = $rules->preview($actor, $chosen, $result['followup_selected'], Input::id($query['rule_revision']),
                            isset($query['rule_after']) ? Input::id($query['rule_after']) : 0, RenewalFollowups::clock());
                    }
                }
            } else {
                $result = (new Queries($db))->read($actor, $chosen, $view, $query);
            }
            if ($view === 'handovers' && isset($result['delays'])) {
                $result['delay_issues'] = (new CustomerSuite\DeliveryMilestones($db))->issuesForDelays($chosen, $result['id'], $result['delays']);
            }
            if ($view === 'subscriptions' && !isset($query['id']) && isset($query['simulate'])) {
                try {
                    $result['simulation'] = (new Queries($db))->read($actor,$chosen,'entitlement-simulation',$query);
                } catch (BusinessError $failure) {
                    http_response_code($failure->status);
                    $result['simulation_error'] = $failure->getMessage();
                }
            }
            if ($view === 'subscriptions' && isset($query['id'], $query['renewal_case'], $links['retention'])) {
                $month = Input::text($query['month'] ?? gmdate('Y-m'), '最后服务月', 7);
                SubscriptionTerms::month($month);
                $result['renewal_back'] = ['company' => $chosen, 'view' => 'retention', 'month' => $month,
                    'id' => Input::id($query['renewal_case'])];
                foreach (['renewal_before' => 'before', 'related_before' => 'related_before'] as $source => $target) {
                    if (isset($query[$source])) {
                        $result['renewal_back'][$target] = Input::id($query[$source]);
                    }
                }
            }
            if ($view === 'subscriptions' && isset($query['id'],$query['statement'])) {
                $statement = (new CustomerSuite\SubscriptionBilling($db))->detail($actor,$chosen,Input::id($query['statement']));
                if ($statement['subscription_id'] !== $result['subscription_id']) {
                    throw new BusinessError('该订阅没有此账单。',404);
                }
                $result['statement'] = $statement;
            }
            if ($view === 'subscriptions' && isset($query['id']) && $actor->has($chosen,'manager','finance','meter')) {
                $result['usage'] = (new CustomerSuite\UsageEvents($db))->workbench($actor,$chosen,$result['subscription_id'],$query);
            }
            if ($view === 'batches' && !isset($query['id'])) {
                $result['kinds'] = (new BatchJobs($db))->availableKinds($actor, $chosen);
                $result['kind'] = Input::text($query['kind'] ?? array_key_first($result['kinds']), '任务类型', 32);
                $result['candidates'] = (new Queries($db))->read($actor, $chosen, 'batch-candidates', [
                    'kind' => $result['kind'], 'before' => $query['candidates_before'] ?? null,
                ]);
            }
            if ($view === 'accounts' && isset($query['id'])) {
                $result['contacts'] = (new Queries($db))->read($actor, $chosen, 'contacts', ['id' => $query['id']])['items'];
                if (isset($query['merge_source'])) {
                    $result['merge_preview'] = (new CustomerSuite\Accounts($db))->mergePreview($actor, $chosen,
                        $result['id'], Input::id($query['merge_source'], '被归并档案编号'));
                }
            }
            if ($view === 'renewals' && isset($query['id'])) {
                $outreach = new Outreach($db);
                $result['outreach'] = $outreach->related($actor, $chosen, $result['id'],
                    isset($query['outreach_after']) ? Input::id($query['outreach_after']) : 0);
                $result['contacts'] = $result['is_current'] ? $outreach->contacts($actor, $chosen, $result['id']) : [];
            }
            if ($view === 'success-contracts' && isset($query['id'], $query['snapshot'])) {
                $snapshot = (new Queries($db))->read($actor, $chosen, 'health', ['id' => $query['snapshot']]);
                if ($snapshot['agreement_id'] !== $result['id']) {
                    throw new BusinessError('未找到此合同的健康度记录。', 404);
                }
                $result['snapshot'] = $snapshot;
            }
            if ($view === 'reports' && !isset($query['id']) && $actor->has($chosen, 'manager')) {
                $result['fx_sets'] = (new Queries($db))->read($actor, $chosen, 'report-rates', [])['items'];
                $result['eligible_companies'] = [];
                foreach ($companies as $eligible) {
                    if (($eligible['id'] === $chosen || $eligible['parent_id'] === $chosen)
                        && $actor->has($eligible['id'], 'manager')) {
                        $result['eligible_companies'][$eligible['id']] = $eligible['name'];
                    }
                }
            }
        }
    }
} catch (BusinessError $failure) {
    http_response_code($failure->status);
    $result = null;
    $error = $failure->getMessage();
    if (isset($failure->details['current_version'])) {
        $error .= ' 当前版本 ' . (int) $failure->details['current_version'] . '。';
    }
    if (isset($failure->details['owner']['display_name'])) {
        $error .= ' 当前负责人 ' . $failure->details['owner']['display_name'] . '。';
    }
} catch (Throwable $failure) {
    http_response_code(503);
    $result = null;
    $error = '服务暂时不可用。请稍后重试。';
    error_log('Customer Suite workbench: ' . $failure::class . ' ' . $failure->getCode());
}

$csrf = $session?->csrf() ?? '';
require dirname(__DIR__) . '/templates/layout.php';
