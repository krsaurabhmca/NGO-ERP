<?php

namespace App\Core;
use App\Models\Setting;
use App\Models\Permission;
use App\Helpers\CryptoHelper;

class Controller
{
    protected $globalSettings = [];
    private $_currentAdminUser = null;

    public function __construct()
    {
        // Load global settings once per request
        $settingModel = new Setting();
        $settings = $settingModel->all();
        foreach ($settings as $s) {
            $value = $s->key_value;
            if (CryptoHelper::isEncrypted($value)) {
                $decrypted = CryptoHelper::decrypt($value);
                if ($decrypted !== null) {
                    $value = $decrypted;
                }
            }
            $this->globalSettings[$s->key_name] = $value;
        }

        // Seed default permissions — only once via DB flag
        $permModel = new Permission();
        if (!$permModel->isSeeded()) {
            $permModel->seedDefaults();
        }
    }

    protected function checkModuleAccess($module)
    {
        if (!isset($_SESSION['user_id'])) {
            $_SESSION['error'] = 'Access denied. Please login.';
            return $this->redirect('auth');
        }

        $userId = (int) $_SESSION['user_id'];

        // Verify current user & role from DB once per request so stale sessions or role updates never cause false 403s
        if ($this->_currentAdminUser === null) {
            $db = Database::getInstance();
            $stmt = $db->prepare("
                SELECT u.id, u.role_id, u.status, r.name AS role_name
                FROM users u
                LEFT JOIN roles r ON u.role_id = r.id
                WHERE u.id = :id
                LIMIT 1
            ");
            $stmt->execute([':id' => $userId]);
            $this->_currentAdminUser = $stmt->fetch() ?: false;
        }

        if (!$this->_currentAdminUser || ($this->_currentAdminUser->status ?? '') !== 'active') {
            unset($_SESSION['user_id'], $_SESSION['user_name'], $_SESSION['user_email'], $_SESSION['role_id'], $_SESSION['login_type']);
            $_SESSION['error'] = 'Your session has expired. Please login again.';
            return $this->redirect('auth');
        }

        $roleId = (int) ($this->_currentAdminUser->role_id ?? 0);
        $_SESSION['role_id'] = $roleId;

        // Super Admin (role_id = 1 or role named 'Super Admin') has full access
        if ($roleId === 1 || strcasecmp(trim($this->_currentAdminUser->role_name ?? ''), 'Super Admin') === 0) {
            return true;
        }

        $permModel = new Permission();

        // Check if user has individual permission override
        if ($permModel->userHasModuleAccess($userId, $module)) {
            return true;
        }

        // Fallback to role-based permission
        if (!$permModel->roleHasModuleAccess($roleId, $module)) {
            if ($module === 'dashboard') {
                // If user lacks dashboard access but has access to another module, redirect there instead of trapping on 403
                $fallbackUrl = $this->findFirstPermittedRoute($permModel, $userId, $roleId);
                if ($fallbackUrl !== null) {
                    return $this->redirect($fallbackUrl);
                }
                $this->loadErrorPage(403, 'You do not have permission to access the admin dashboard.');
                exit;
            }
            $_SESSION['error'] = 'You do not have permission to access this module.';
            return $this->redirect('admin/dashboard');
        }

        return true;
    }

    private function findFirstPermittedRoute(Permission $permModel, int $userId, int $roleId): ?string
    {
        $permRoutes = [
            'Slider Manager' => 'admin/cms/slider',
            'About Page' => 'admin/cms/about',
            'Gallery' => 'admin/cms/gallery',
            'Certificates' => 'admin/cms/certificates',
            'Achievements' => 'admin/cms/achievements',
            'Policies' => 'admin/cms/policies',
            'News Manager' => 'admin/news',
            'Notices Manager' => 'admin/notices',
            'Projects' => 'admin/projects',
            'Crowdfunding' => 'admin/campaigns',
            'Job Postings' => 'admin/careers',
            'Interns' => 'admin/careers/interns',
            'Employees' => 'admin/careers/employees',
            'Applications' => 'admin/careers/applications',
            'Contact Inquiries' => 'admin/contacts',
            'All Members' => 'admin/members',
            'Member Requests' => 'admin/members?status=pending',
            'Membership Fees' => 'admin/members/fees',
            'Designations' => 'admin/designations',
            'Donors' => 'admin/donors',
            'Beneficiaries' => 'admin/beneficiaries',
            'All Donations' => 'admin/finance/donations',
            'Expenses' => 'admin/finance/expenses',
            'Financial Reports' => 'admin/finance/reports',
            'Partners' => 'admin/partners',
            'User Management' => 'admin/users',
            'Organization' => 'admin/settings/organization',
            'SMTP Settings' => 'admin/settings/smtp',
            'Payment Gateways' => 'admin/settings/payments',
            'Templates' => 'admin/settings/templates',
        ];

        $granted = [];
        foreach ($permModel->getUserPermissions($userId) as $p) {
            $granted[$p->name] = true;
        }
        foreach ($permModel->getRolePermissions($roleId) as $p) {
            $granted[$p->name] = true;
        }

        foreach ($permRoutes as $permName => $route) {
            if (isset($granted[$permName])) {
                return $route;
            }
        }
        return null;
    }

    public function view($view, $data = [])
    {
        $data['globalSettings'] = $this->globalSettings;
        
        $file = BASE_PATH . "app/views/{$view}.php";
        if (!file_exists($file)) {
            error_log("View not found: {$view}.php");
            $this->loadErrorPage(500, 'Internal Server Error');
            exit;
        }
        extract($data, EXTR_SKIP);
        require_once $file;
    }

    public function redirect($url)
    {
        header("Location: " . url($url));
        exit;
    }

    protected function loadErrorPage($code, $message)
    {
        http_response_code($code);
        $file = BASE_PATH . "app/views/errors/{$code}.php";
        if (file_exists($file)) {
            require $file;
        } else {
            echo "<!DOCTYPE html><html><head><title>{$code} - {$message}</title><style>body{font-family:sans-serif;text-align:center;padding:4rem;color:#666;}h1{font-size:4rem;color:#dc3545;}</style></head><body><h1>{$code}</h1><p>{$message}</p></body></html>";
        }
    }
}
