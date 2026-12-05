<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Helpers\DatabaseManager;
use App\Models\AuditLog;
use App\Models\User;

class DatabaseToolsController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        if (!isset($_SESSION['user_id'])) {
            $this->redirect('auth');
        }
        if (($_SESSION['role_id'] ?? 0) != 1) {
            $_SESSION['error'] = 'Access denied. Only Super Admin can manage database tools.';
            $this->redirect('admin/dashboard');
        }
    }

    public function index()
    {
        $pdo = Database::getInstance();
        $stats = DatabaseManager::getTableStats($pdo);

        return $this->view('admin/settings/database', [
            'title' => 'Database & Demo Data',
            'stats' => $stats,
        ]);
    }

    public function seedDemo()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('admin/settings/database');
        }

        $resetBefore = !empty($_POST['reset_before_seed']);
        $pdo = Database::getInstance();

        try {
            $counts = DatabaseManager::seedDemoData($pdo, [
                'reset_before_seed' => $resetBefore,
                'admin_user_id' => (int) ($_SESSION['user_id'] ?? 1),
                'preserve_settings' => true,
            ]);

            AuditLog::log('seed_demo', 'database', 0, null, [
                'reset_before_seed' => $resetBefore,
                'counts' => $counts,
            ]);

            $_SESSION['success'] = 'Meaningful demo data loaded successfully across all modules (demo member login password: Member@123).';
        } catch (\Exception $e) {
            error_log('[DatabaseTools] Demo seed failed: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to load demo data: ' . $e->getMessage();
        }

        $this->redirect('admin/settings/database');
    }

    public function reset()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->redirect('admin/settings/database');
        }

        $confirmText = strtoupper(trim($_POST['confirm_text'] ?? ''));
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if ($confirmText !== 'RESET') {
            $_SESSION['error'] = 'Confirmation failed. Please type RESET exactly to confirm database reset.';
            $this->redirect('admin/settings/database');
        }

        $userModel = new User();
        $currentUser = $userModel->find((int) $_SESSION['user_id']);
        if (!$currentUser || !password_verify($confirmPassword, $currentUser->password)) {
            $_SESSION['error'] = 'Incorrect administrator password. Database was not reset.';
            $this->redirect('admin/settings/database');
        }

        $preserveSettings = !empty($_POST['preserve_settings']);
        $pdo = Database::getInstance();

        try {
            DatabaseManager::resetDatabase($pdo, [
                'preserve_user_id' => (int) $_SESSION['user_id'],
                'preserve_settings' => $preserveSettings,
            ]);

            AuditLog::log('reset_database', 'database', 0, null, [
                'preserve_settings' => $preserveSettings,
            ]);

            $_SESSION['success'] = 'Database has been reset to a clean baseline state. Your Super Admin account remains active.';
        } catch (\Exception $e) {
            error_log('[DatabaseTools] Database reset failed: ' . $e->getMessage());
            $_SESSION['error'] = 'Database reset failed: ' . $e->getMessage();
        }

        $this->redirect('admin/settings/database');
    }
}
