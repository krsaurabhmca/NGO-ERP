<?php

namespace App\Helpers;

use PDO;

class DatabaseManager
{
    /**
     * Generate a v4 UUID string.
     */
    public static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Resolve storage/uploads path even in standalone installer context.
     */
    private static function getUploadPath(): string
    {
        if (defined('UPLOAD_PATH')) {
            return rtrim(UPLOAD_PATH, '/\\') . '/';
        }
        return rtrim(__DIR__ . '/../../storage/uploads', '/\\') . '/';
    }

    /**
     * Fetch row counts across key tables for the Database Tools overview.
     */
    public static function getTableStats(PDO $pdo): array
    {
        $tables = [
            'projects' => 'Projects',
            'campaigns' => 'Campaigns',
            'donations' => 'Donations',
            'expenses' => 'Expenses',
            'members' => 'Members',
            'donors' => 'Donors',
            'beneficiaries' => 'Beneficiaries',
            'news' => 'News Articles',
            'notices' => 'Notices',
            'careers' => 'Job Postings',
            'job_applications' => 'Applications',
            'partners' => 'Partners',
            'contact_inquiries' => 'Inquiries',
            'cms_media' => 'CMS Media Items',
            'users' => 'Admin Users',
            'audit_logs' => 'Audit Logs',
        ];

        $existingTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $existingMap = array_flip($existingTables);

        $stats = [];
        foreach ($tables as $table => $label) {
            $count = 0;
            if (isset($existingMap[$table])) {
                $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            }
            $stats[$table] = [
                'label' => $label,
                'count' => $count,
            ];
        }

        return $stats;
    }

    /**
     * Reset the database to a clean baseline state.
     * Preserves the active Super Admin account so the administrator is never locked out,
     * and optionally preserves settings (Organization, SMTP, Payment Gateways).
     */
    public static function resetDatabase(PDO $pdo, array $options = []): array
    {
        $preserveUserId = isset($options['preserve_user_id']) ? (int) $options['preserve_user_id'] : null;
        $preserveSettings = !empty($options['preserve_settings']);

        $existingTables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $existingMap = array_flip($existingTables);

        // 1. Back up active Super Admin (or first Super Admin) before wiping users/roles
        $preservedAdmin = null;
        if (isset($existingMap['users'])) {
            if ($preserveUserId) {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id LIMIT 1");
                $stmt->execute([':id' => $preserveUserId]);
                $preservedAdmin = $stmt->fetch(PDO::FETCH_ASSOC);
            }
            if (!$preservedAdmin) {
                $stmt = $pdo->query("SELECT * FROM users WHERE role_id = 1 ORDER BY id ASC LIMIT 1");
                $preservedAdmin = $stmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        // 2. Back up settings if requested
        $preservedSettings = [];
        if ($preserveSettings && isset($existingMap['settings'])) {
            $preservedSettings = $pdo->query("SELECT key_name, key_value, group_name FROM settings")->fetchAll(PDO::FETCH_ASSOC);
        }

        // 3. Truncate all tables safely
        $tablesToTruncate = [
            'user_permissions',
            'role_permissions',
            'audit_logs',
            'login_attempts',
            'registration_attempts',
            'job_applications',
            'careers',
            'project_gallery',
            'projects',
            'donations',
            'campaigns',
            'expenses',
            'expense_categories',
            'members',
            'designations',
            'donors',
            'beneficiaries',
            'assistance_types',
            'success_stories',
            'testimonials',
            'news',
            'notices',
            'partners',
            'contact_inquiries',
            'cms_media',
            'cms_pages',
            'students',
            'settings',
            'users',
            'permissions',
            'roles',
        ];

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tablesToTruncate as $table) {
                if (isset($existingMap[$table])) {
                    $pdo->exec("TRUNCATE TABLE `{$table}`");
                }
            }

            // 4. Re-seed baseline roles
            $roles = [
                ['Super Admin', 'Full system access'],
                ['Admin', 'Administrative access'],
                ['Manager', 'Management level access'],
                ['Accountant', 'Financial access'],
                ['Data Entry Operator', 'Basic data entry'],
            ];
            $roleStmt = $pdo->prepare("INSERT INTO roles (name, description) VALUES (?, ?)");
            foreach ($roles as $r) {
                $roleStmt->execute($r);
            }

            // 5. Restore Super Admin user (with role_id = 1)
            $userStmt = $pdo->prepare(
                "INSERT INTO users (uuid, role_id, name, email, password, phone, status, created_at) VALUES (?, 1, ?, ?, ?, ?, 'active', NOW())"
            );
            if ($preservedAdmin) {
                $userStmt->execute([
                    $preservedAdmin['uuid'] ?: self::uuid(),
                    $preservedAdmin['name'] ?: 'Super Admin',
                    $preservedAdmin['email'],
                    $preservedAdmin['password'],
                    $preservedAdmin['phone'] ?? null,
                ]);
                $restoredUserId = (int) $pdo->lastInsertId();
            } else {
                $userStmt->execute([
                    self::uuid(),
                    'Super Admin',
                    'admin@example.com',
                    password_hash('password', PASSWORD_DEFAULT),
                    null,
                ]);
                $restoredUserId = (int) $pdo->lastInsertId();
            }

            // 6. Seed default permissions & assign all to Super Admin role
            self::seedDefaultPermissions($pdo);

            // 7. Seed default assistance types & expense categories
            self::seedReferenceLists($pdo);

            // 8. Seed baseline cms_pages ('about')
            $stmt = $pdo->prepare(
                "INSERT INTO cms_pages (uuid, page_key, title, mission, vision, content) VALUES (?, 'about', ?, ?, ?, ?)"
            );
            $stmt->execute([
                self::uuid(),
                'About Our NGO',
                'To empower communities through sustainable development and education.',
                'A world where every individual has the opportunity to thrive and succeed.',
                'Welcome to our organization. We are dedicated to making a difference.',
            ]);

            // 9. Restore or reset settings
            if ($preserveSettings && !empty($preservedSettings)) {
                $setStmt = $pdo->prepare("INSERT IGNORE INTO settings (key_name, key_value, group_name) VALUES (?, ?, ?)");
                foreach ($preservedSettings as $s) {
                    $setStmt->execute([$s['key_name'], $s['key_value'], $s['group_name']]);
                }
            } else {
                self::seedDefaultSettings($pdo);
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        // Reset cached permission flag in session so sidebar/middleware stay in sync
        if (session_status() === PHP_SESSION_ACTIVE) {
            unset($_SESSION['_permissions_seeded']);
            if ($restoredUserId) {
                $_SESSION['user_id'] = $restoredUserId;
                $_SESSION['role_id'] = 1;
            }
        }

        // Remove generated demo media directory (never touches user uploads)
        self::cleanupDemoFiles();

        return [
            'restored_user_id' => $restoredUserId,
            'preserved_settings' => $preserveSettings,
        ];
    }

    /**
     * Populate meaningful, cohesive NGO demo data across all active modules.
     */
    public static function seedDemoData(PDO $pdo, array $options = []): array
    {
        $resetBefore = !empty($options['reset_before_seed']);
        $adminUserId = isset($options['admin_user_id']) ? (int) $options['admin_user_id'] : 1;
        $preserveSettings = array_key_exists('preserve_settings', $options) ? (bool) $options['preserve_settings'] : true;

        if ($resetBefore) {
            $res = self::resetDatabase($pdo, [
                'preserve_user_id' => $adminUserId,
                'preserve_settings' => $preserveSettings,
            ]);
            $adminUserId = $res['restored_user_id'];
        } else {
            // Ensure schema supports 'document' category in cms_media even on older installs
            self::ensureSchemaCompatibility($pdo);
            self::seedReferenceLists($pdo);
        }

        // Verify adminUserId actually exists before referencing in FK columns
        $stmt = $pdo->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([$adminUserId]);
        if (!$stmt->fetchColumn()) {
            $adminUserId = (int) ($pdo->query("SELECT id FROM users ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 0);
        }
        $fkAdminId = $adminUserId > 0 ? $adminUserId : null;

        // Generate crisp local SVG visuals and PDF compliance docs under storage/uploads/demo/
        $assets = self::createDemoAssets();

        $counts = [];

        // 1. Organization showcase & policies settings (never overwrite SMTP or Payment Gateway secrets)
        $counts['settings'] = self::seedDemoOrganizationSettings($pdo);

        // 2. CMS About Page & Core Values
        $counts['cms_pages'] = self::seedDemoCmsAbout($pdo, $assets['about_banner']);

        // 3. CMS Media (slider, gallery, certificate, achievement, document)
        $counts['cms_media'] = self::seedDemoCmsMedia($pdo, $assets);

        // 4. Designations & Members
        $designationMap = self::seedDemoDesignations($pdo);
        $memberMap = self::seedDemoMembers($pdo, $designationMap, $assets);
        $counts['designations'] = count($designationMap);
        $counts['members'] = count($memberMap);

        // 5. Donors & Beneficiaries
        $donorCount = self::seedDemoDonors($pdo);
        $beneficiaryCount = self::seedDemoBeneficiaries($pdo, $assets);
        $counts['donors'] = $donorCount;
        $counts['beneficiaries'] = $beneficiaryCount;

        // 6. Projects & Project Gallery
        $counts['projects'] = self::seedDemoProjects($pdo, $assets);

        // 7. Campaigns, Donations & Expenses
        $campaignMap = self::seedDemoCampaigns($pdo, $assets);
        $counts['campaigns'] = count($campaignMap);
        $counts['donations'] = self::seedDemoDonations($pdo, $campaignMap, $memberMap, $fkAdminId);
        $counts['expenses'] = self::seedDemoExpenses($pdo);

        // Sync derived totals so Dashboard, Campaigns, and Donors match 100%
        self::syncDerivedTotals($pdo);

        // 8. News & Notices
        $counts['news'] = self::seedDemoNews($pdo, $assets);
        $counts['notices'] = self::seedDemoNotices($pdo);

        // 9. Careers & Job Applications
        $counts['careers_and_applications'] = self::seedDemoCareersAndApplications($pdo);

        // 10. Partners & Contact Inquiries
        $counts['partners'] = self::seedDemoPartners($pdo, $assets);
        $counts['contact_inquiries'] = self::seedDemoInquiries($pdo);

        return $counts;
    }

    private static function ensureSchemaCompatibility(PDO $pdo): void
    {
        try {
            $pdo->exec("ALTER TABLE cms_media MODIFY COLUMN category ENUM('slider','gallery','certificate','achievement','document') NOT NULL DEFAULT 'gallery'");
        } catch (\Exception $e) {
            // Ignore if already compatible
        }
    }

    private static function seedDefaultPermissions(PDO $pdo): void
    {
        $defaults = [
            ['Dashboard', 'dashboard'],
            ['Slider Manager', 'cms'],
            ['About Page', 'cms'],
            ['Gallery', 'cms'],
            ['Certificates', 'cms'],
            ['Achievements', 'cms'],
            ['Policies', 'cms'],
            ['News Manager', 'news'],
            ['Notices Manager', 'notices'],
            ['Projects', 'projects'],
            ['Crowdfunding', 'campaigns'],
            ['Job Postings', 'careers'],
            ['Interns', 'careers'],
            ['Employees', 'careers'],
            ['Applications', 'careers'],
            ['Contact Inquiries', 'contacts'],
            ['All Members', 'members'],
            ['Member Requests', 'members'],
            ['Membership Fees', 'members'],
            ['Designations', 'members'],
            ['Donors', 'stakeholders'],
            ['Beneficiaries', 'stakeholders'],
            ['All Donations', 'finance'],
            ['Expenses', 'finance'],
            ['Financial Reports', 'finance'],
            ['User Management', 'users'],
            ['Organization', 'settings'],
            ['SMTP Settings', 'settings'],
            ['Payment Gateways', 'settings'],
            ['Templates', 'settings'],
            ['Partners', 'partners'],
        ];

        $insertPerm = $pdo->prepare("INSERT IGNORE INTO permissions (name, module) VALUES (?, ?)");
        foreach ($defaults as $perm) {
            $insertPerm->execute($perm);
        }

        $permIds = $pdo->query("SELECT id FROM permissions")->fetchAll(PDO::FETCH_COLUMN);
        $assign = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (1, ?)");
        foreach ($permIds as $pid) {
            $assign->execute([$pid]);
        }
    }

    private static function seedReferenceLists(PDO $pdo): void
    {
        $assistanceTypes = ['Education', 'Medical', 'Food', 'Housing', 'Employment', 'Legal Aid', 'Elderly Care', 'Child Welfare'];
        $stmt = $pdo->prepare("INSERT IGNORE INTO assistance_types (uuid, name) VALUES (?, ?)");
        foreach ($assistanceTypes as $type) {
            $stmt->execute([self::uuid(), $type]);
        }

        $expenseCategories = ['General', 'Office Supplies', 'Utilities', 'Salaries', 'Travel', 'Events', 'Maintenance', 'Marketing', 'Other'];
        $stmt = $pdo->prepare("INSERT IGNORE INTO expense_categories (uuid, name) VALUES (?, ?)");
        foreach ($expenseCategories as $cat) {
            $stmt->execute([self::uuid(), $cat]);
        }
    }

    private static function seedDefaultSettings(PDO $pdo): void
    {
        $defaults = [
            ['ngo_name', 'NGO HELP', 'organization'],
            ['ngo_email', 'info@ngohelp.org', 'organization'],
            ['ngo_phone', '+91 98765 43210', 'organization'],
            ['ngo_address', '123 Charity Lane, Mumbai, India', 'organization'],
            ['ngo_website', 'https://www.ngohelp.org', 'organization'],
            ['github_repo_url', 'https://github.com/krsaurabhmca/NGO-ERP.git', 'organization'],
            ['ngo_logo', '', 'organization'],
            ['ngo_favicon', '', 'organization'],
            ['ngo_signature', '', 'organization'],
            ['ngo_pan', '', 'organization'],
            ['ngo_12a_reg_no', '', 'organization'],
            ['ngo_80g_reg_no', '', 'organization'],
            ['ngo_80g_validity', '', 'organization'],
            ['ngo_fcra_reg_no', '', 'organization'],
            ['ngo_csr_reg_no', '', 'organization'],
            ['ngo_tax_exemption_note', '', 'organization'],
            ['id_prefix_member', 'MEM', 'organization'],
            ['id_prefix_donor', 'DNR', 'organization'],
            ['id_prefix_beneficiary', 'BEN', 'organization'],
            ['id_prefix_project', 'PROJ', 'organization'],
            ['social_facebook', '', 'organization'],
            ['social_twitter', '', 'organization'],
            ['social_instagram', '', 'organization'],
            ['social_linkedin', '', 'organization'],
            ['social_youtube', '', 'organization'],
            ['ngo_map_embed', '', 'organization'],
            ['show_social_facebook', '1', 'organization'],
            ['show_social_twitter', '1', 'organization'],
            ['show_social_instagram', '1', 'organization'],
            ['show_social_linkedin', '1', 'organization'],
            ['show_social_youtube', '1', 'organization'],
            ['radio_enabled', '0', 'organization'],
            ['radio_name', '', 'organization'],
            ['radio_frequency', '', 'organization'],
            ['radio_stream_url', '', 'organization'],
            ['radio_logo', '', 'organization'],
            ['radio_external_logo', '', 'organization'],
            ['radio_default_volume', '80', 'organization'],
            ['radio_autoplay', '0', 'organization'],
            ['radio_position', 'bottom-left', 'organization'],
            ['timezone', 'Asia/Kolkata', 'localization'],
            ['currency_symbol', '₹', 'localization'],
            ['currency_code', 'INR', 'localization'],
            ['contact_page_status', 'active', 'contact_page'],
            ['show_google_map', 'yes', 'contact_page'],
            ['smtp_host', '', 'smtp'],
            ['smtp_port', '587', 'smtp'],
            ['smtp_user', '', 'smtp'],
            ['smtp_pass', '', 'smtp'],
            ['smtp_encryption', 'tls', 'smtp'],
            ['smtp_from_name', 'NGO HELP', 'smtp'],
            ['smtp_from_email', 'noreply@ngohelp.org', 'smtp'],
            ['razorpay_key_id', '', 'payments'],
            ['razorpay_key_secret', '', 'payments'],
            ['phonepe_merchant_id', '', 'payments'],
            ['phonepe_salt_key', '', 'payments'],
            ['phonepe_salt_index', '1', 'payments'],
            ['phonepe_environment', 'sandbox', 'payments'],
            ['active_online_gateway', '', 'payments'],
            [
                'template_certificate',
                "This is to certify that\n{name}\nhas successfully completed the internship program\nfor the position of {position} at\n{ngo_name}\nDuration: {duration}",
                'template'
            ],
            [
                'template_offer_letter',
                "Dear {name},\n\nWe are pleased to offer you the position of {position} at {ngo_name}. After reviewing your qualifications and interview performance, we are confident that you will make a valuable contribution to our team.\n\nThe details of your internship offer are as follows:\n\nPosition: {position}\nDuration: {duration}\nStipend: {stipend}\nReporting: Head Office\nStart Date: {date}\n\nPlease confirm your acceptance of this offer by replying to this email within 5 business days. We look forward to welcoming you to our team and providing you with a rewarding internship experience.\n\nIf you have any questions, please do not hesitate to contact us.\n\nWe wish you a fulfilling journey with us.\n\nSincerely,\n{ngo_name}",
                'template'
            ],
            [
                'template_email_acceptance',
                '<p>Dear <strong>{name}</strong>,</p><p>Congratulations! We are pleased to inform you that your application for <strong>{position}</strong> has been accepted.</p>',
                'template'
            ],
            [
                'template_email_rejection',
                '<p>Dear <strong>{name}</strong>,</p><p>Thank you for your interest in <strong>{position}</strong>. After careful review, we regret to inform you that we are unable to move forward at this time.</p>',
                'template'
            ],
        ];

        $stmt = $pdo->prepare("INSERT IGNORE INTO settings (key_name, key_value, group_name) VALUES (?, ?, ?)");
        foreach ($defaults as $row) {
            $stmt->execute($row);
        }
    }

    private static function seedDemoOrganizationSettings(PDO $pdo): int
    {
        $entries = [
            ['ngo_name', 'Asha Kiran Welfare Foundation', 'organization'],
            ['ngo_email', 'contact@ashakiranfoundation.org', 'organization'],
            ['ngo_phone', '+91 98204 56789', 'organization'],
            ['ngo_whatsapp', '+91 98204 56789', 'organization'],
            ['ngo_address', '42 Seva Sadan Marg, Shivaji Nagar, Pune, Maharashtra 411005', 'organization'],
            ['ngo_website', 'https://www.ashakiranfoundation.org', 'organization'],
            ['ngo_pan', 'AAATA4821K', 'organization'],
            ['ngo_12a_reg_no', 'AAATA4821KE20184', 'organization'],
            ['ngo_80g_reg_no', 'AAATA4821KF20189', 'organization'],
            ['ngo_80g_validity', 'AY 2022-23 to AY 2027-28', 'organization'],
            ['ngo_fcra_reg_no', '083781942', 'organization'],
            ['ngo_csr_reg_no', 'CSR00014892', 'organization'],
            ['ngo_tax_exemption_note', 'All voluntary donations are eligible for 50% tax deduction under Section 80G of the Income Tax Act, 1961.', 'organization'],
            ['ngo_footer_credits', 'Copyright &copy; ' . date('Y') . ' Asha Kiran Welfare Foundation. Registered Non-Profit Trust (80G &amp; 12A Certified).', 'organization'],
            ['social_facebook', 'https://facebook.com/ashakiranfoundation', 'organization'],
            ['social_twitter', 'https://x.com/ashakiranngo', 'organization'],
            ['social_instagram', 'https://instagram.com/ashakiranfoundation', 'organization'],
            ['social_linkedin', 'https://linkedin.com/company/asha-kiran-foundation', 'organization'],
            ['social_youtube', 'https://youtube.com/@ashakiranfoundation', 'organization'],
            ['show_social_facebook', '1', 'organization'],
            ['show_social_twitter', '1', 'organization'],
            ['show_social_instagram', '1', 'organization'],
            ['show_social_linkedin', '1', 'organization'],
            ['show_social_youtube', '1', 'organization'],
            ['contact_page_status', 'active', 'contact_page'],
            ['show_google_map', 'no', 'contact_page'],
            ['id_prefix_member', 'MEM', 'organization'],
            ['id_prefix_donor', 'DNR', 'organization'],
            ['id_prefix_beneficiary', 'BEN', 'organization'],
            ['id_prefix_project', 'PROJ', 'organization'],
            [
                'policy_privacy',
                '<h3>Privacy Policy</h3><p>Asha Kiran Welfare Foundation respects the privacy of our donors, volunteers, members, and beneficiaries. Personal details collected during donations, membership registration, or career applications are used strictly for statutory compliance (including 80G tax receipts), program communication, and internal governance.</p><p>We never sell, rent, or trade donor or member contact information with third parties.</p>',
                'policies'
            ],
            [
                'policy_terms',
                '<h3>Terms &amp; Conditions</h3><p>By accessing this portal or making a contribution, you confirm that funds donated are from legitimate sources and comply with applicable Indian regulations. Official 80G receipts are issued electronically upon payment confirmation.</p>',
                'policies'
            ],
            [
                'policy_refund',
                '<h3>Donation Refund &amp; Cancellation Policy</h3><p>Donations made toward charitable causes are generally non-refundable. However, if an erroneous duplicate transaction or incorrect amount occurred due to a technical issue, please write to <strong>contact@ashakiranfoundation.org</strong> within 7 working days with the transaction ID and payment receipt for review and reversal.</p>',
                'policies'
            ],
        ];

        $upsert = $pdo->prepare(
            "INSERT INTO settings (key_name, key_value, group_name) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE key_value = VALUES(key_value), group_name = VALUES(group_name)"
        );
        foreach ($entries as $entry) {
            $upsert->execute($entry);
        }
        return count($entries);
    }

    private static function seedDemoCmsAbout(PDO $pdo, ?string $bannerPath): int
    {
        $title = 'Empowering Grassroots Communities Across Rural India';
        $mission = 'To ensure equitable access to quality education, clean drinking water, preventive healthcare, and sustainable livelihoods for underserved rural and urban-slum families.';
        $vision = 'A self-reliant, compassionate society where every child learns with dignity, every family drinks safe water, and every woman has economic agency.';
        $content = '<p>Founded in 2016 in Pune, <strong>Asha Kiran Welfare Foundation</strong> partners directly with gram panchayats, community health workers, and local educators across Maharashtra and neighboring states. Over the past decade, our programs have reached more than 14,500 beneficiaries through transparent, measurable, community-led interventions.</p><p>From solar-powered village water filtration kiosks in drought-prone Marathwada to smart learning hubs for first-generation schoolgoers, every rupee contributed goes directly toward verified grassroots impact with full 12A/80G audit accountability.</p>';

        $stmt = $pdo->prepare("SELECT id FROM cms_pages WHERE page_key = 'about' LIMIT 1");
        $stmt->execute();
        $exists = $stmt->fetchColumn();

        if ($exists) {
            $sql = "UPDATE cms_pages SET
                title = ?, image = ?, mission = ?, vision = ?, content = ?,
                value_integrity_title = ?, value_integrity_desc = ?, value_integrity_icon = ?,
                value_compassion_title = ?, value_compassion_desc = ?, value_compassion_icon = ?,
                value_innovation_title = ?, value_innovation_desc = ?, value_innovation_icon = ?,
                value_collaboration_title = ?, value_collaboration_desc = ?, value_collaboration_icon = ?
                WHERE page_key = 'about'";
            $pdo->prepare($sql)->execute([
                $title,
                $bannerPath,
                $mission,
                $vision,
                $content,
                'Transparency & Integrity',
                'Every project undergoes quarterly social and financial audits with open impact reporting.',
                'fas fa-shield-alt',
                'Dignity & Compassion',
                'We serve communities as equal partners, prioritizing local voices and lasting self-reliance.',
                'fas fa-heart',
                'Grassroots Innovation',
                'Deploying solar water ATMs, bilingual digital classrooms, and mobile diagnostics at low cost.',
                'fas fa-lightbulb',
                'Community Collaboration',
                'Working alongside panchayats, schools, CSR partners, and 300+ active volunteers.',
                'fas fa-users',
            ]);
        } else {
            $sql = "INSERT INTO cms_pages (
                uuid, page_key, title, image, mission, vision, content,
                value_integrity_title, value_integrity_desc, value_integrity_icon,
                value_compassion_title, value_compassion_desc, value_compassion_icon,
                value_innovation_title, value_innovation_desc, value_innovation_icon,
                value_collaboration_title, value_collaboration_desc, value_collaboration_icon
            ) VALUES (?, 'about', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $pdo->prepare($sql)->execute([
                self::uuid(),
                $title,
                $bannerPath,
                $mission,
                $vision,
                $content,
                'Transparency & Integrity',
                'Every project undergoes quarterly social and financial audits with open impact reporting.',
                'fas fa-shield-alt',
                'Dignity & Compassion',
                'We serve communities as equal partners, prioritizing local voices and lasting self-reliance.',
                'fas fa-heart',
                'Grassroots Innovation',
                'Deploying solar water ATMs, bilingual digital classrooms, and mobile diagnostics at low cost.',
                'fas fa-lightbulb',
                'Community Collaboration',
                'Working alongside panchayats, schools, CSR partners, and 300+ active volunteers.',
                'fas fa-users',
            ]);
        }

        return 1;
    }

    private static function seedDemoCmsMedia(PDO $pdo, array $assets): int
    {
        $items = [
            // Sliders
            ['slider', 'Educating Every Child in Rural India', 'Providing bilingual digital classrooms, school kits, and mentorship to 2,400+ first-generation learners.', $assets['slider_1'], 1],
            ['slider', 'Clean Drinking Water for Every Village', 'Solar-powered community water purification kiosks bringing safe drinking water to 18 drought-hit villages.', $assets['slider_2'], 2],
            ['slider', 'Empowering Women Through Vocational Enterprise', 'Tailoring, digital literacy, and micro-enterprise training helping 850+ women achieve financial independence.', $assets['slider_3'], 3],
            // Gallery
            ['gallery', 'Vidya Jyoti Smart Classroom Launch — Satara', 'Inauguration of our 14th rural digital learning center serving 180 primary school students.', $assets['gallery_1'], 1],
            ['gallery', 'Mobile Health & Eye Screening Camp — Nashik', 'Free cataract screenings, maternal checkups, and essential medicines distributed to 420 villagers.', $assets['gallery_2'], 2],
            ['gallery', 'Solar Water ATM Commissioning — Beed', 'Village women self-help committee taking charge of the new 1,000 LPH solar RO kiosk.', $assets['gallery_3'], 3],
            ['gallery', 'Women Artisan Self-Help Group Exhibition', 'SHG members showcasing handloom and tailored garments at our annual livelihood fair in Pune.', $assets['gallery_4'], 4],
            // Certificates
            ['certificate', 'Income Tax Section 12A Registration', 'Permanent 12A charitable trust registration issued by the Income Tax Department of India.', $assets['cert_1'], 1],
            ['certificate', 'Section 80G Tax Exemption Certificate', 'Valid 80G approval enabling 50% tax deduction for all Indian donors.', $assets['cert_2'], 2],
            ['certificate', 'MCA CSR-1 & NITI Aayog Darpan Seal', 'Registered entity eligible to undertake Corporate Social Responsibility (CSR) programs.', $assets['cert_3'], 3],
            // Achievements
            ['achievement', '14,500+ Lives Impacted Since 2016', 'Crossed 14,500 direct beneficiaries across education, water, health, and livelihood programs.', $assets['achieve_1'], 1],
            ['achievement', 'Maharashtra Grassroots Impact Award 2025', 'Honored for transparent rural water conservation and community-managed solar kiosks.', $assets['achieve_2'], 2],
            ['achievement', '94% Program Utilization Efficiency', 'Audited FY 2025-26 financial statements confirm 94% of funds go directly to field programs.', $assets['achieve_3'], 3],
            // Legal Documents
            ['document', 'Annual Impact & Audited Financial Report FY 2025-26', 'Summary of audited receipts, program disbursements, and beneficiary outcomes.', $assets['doc_1'], 1],
            ['document', 'Trust Registration & Governance Charter', 'Official compliance summary, 12A/80G/CSR-1 details, and board governance policy.', $assets['doc_2'], 2],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM cms_media WHERE category = ? AND title = ?");
        $insert = $pdo->prepare(
            "INSERT INTO cms_media (uuid, category, title, description, file_path, status, sort_order) VALUES (?, ?, ?, ?, ?, 'active', ?)"
        );

        $inserted = 0;
        foreach ($items as [$cat, $title, $desc, $path, $order]) {
            if (empty($path)) {
                continue;
            }
            $check->execute([$cat, $title]);
            if ((int) $check->fetchColumn() === 0) {
                $insert->execute([self::uuid(), $cat, $title, $desc, $path, $order]);
                $inserted++;
            }
        }
        return $inserted;
    }

    private static function seedDemoDesignations(PDO $pdo): array
    {
        $designations = [
            ['Patron Member', 2000.00, 1],
            ['Life Member', 1000.00, 1],
            ['Youth Coordinator', 500.00, 1],
            ['Active Volunteer', 250.00, 1],
            ['Advisory Board Member', 0.00, 0],
        ];

        $map = [];
        $find = $pdo->prepare("SELECT id FROM designations WHERE name = ? LIMIT 1");
        $insert = $pdo->prepare("INSERT INTO designations (uuid, name, monthly_amount, show_in_form) VALUES (?, ?, ?, ?)");

        foreach ($designations as [$name, $amount, $show]) {
            $find->execute([$name]);
            $id = $find->fetchColumn();
            if (!$id) {
                $insert->execute([self::uuid(), $name, $amount, $show]);
                $id = $pdo->lastInsertId();
            }
            $map[$name] = (int) $id;
        }
        return $map;
    }

    private static function seedDemoMembers(PDO $pdo, array $designationMap, array $assets): array
    {
        $year = date('Y');
        $demoPasswordHash = password_hash('Member@123', PASSWORD_DEFAULT);

        $members = [
            [
                'membership_id' => "MEM-{$year}-0001",
                'name' => 'Rajesh Kulkarni',
                'email' => 'rajesh.kulkarni@example.org',
                'phone' => '9822011234',
                'gender' => 'male',
                'dob' => '1984-06-14',
                'blood_group' => 'O+',
                'occupation' => 'Civil Engineer',
                'membership_type' => 'Patron',
                'designation' => 'Patron Member',
                'address_line' => '14 Prabhat Road, Deccan Gymkhana',
                'city' => 'Pune',
                'district' => 'Pune',
                'state' => 'Maharashtra',
                'pin' => '411004',
                'join_date' => date('Y-01-10'),
                'status' => 'active',
            ],
            [
                'membership_id' => "MEM-{$year}-0002",
                'name' => 'Priya Nair',
                'email' => 'priya.nair@example.org',
                'phone' => '9847022345',
                'gender' => 'female',
                'dob' => '1990-11-22',
                'blood_group' => 'A+',
                'occupation' => 'Pediatrician',
                'membership_type' => 'Life',
                'designation' => 'Life Member',
                'address_line' => '28 Panampilly Nagar',
                'city' => 'Kochi',
                'district' => 'Ernakulam',
                'state' => 'Kerala',
                'pin' => '682036',
                'join_date' => date('Y-01-25'),
                'status' => 'active',
            ],
            [
                'membership_id' => "MEM-{$year}-0003",
                'name' => 'Sneha Deshmukh',
                'email' => 'sneha.deshmukh@example.org',
                'phone' => '9765033456',
                'gender' => 'female',
                'dob' => '1995-03-08',
                'blood_group' => 'B+',
                'occupation' => 'School Educator',
                'membership_type' => 'Regular',
                'designation' => 'Youth Coordinator',
                'address_line' => '9 Civil Lines, Near Zero Mile',
                'city' => 'Nagpur',
                'district' => 'Nagpur',
                'state' => 'Maharashtra',
                'pin' => '440001',
                'join_date' => date('Y-02-05'),
                'status' => 'active',
            ],
            [
                'membership_id' => "MEM-{$year}-0004",
                'name' => 'Amitabh Verma',
                'email' => 'amitabh.verma@example.org',
                'phone' => '9415044567',
                'gender' => 'male',
                'dob' => '1992-08-19',
                'blood_group' => 'AB+',
                'occupation' => 'Software Consultant',
                'membership_type' => 'Regular',
                'designation' => 'Active Volunteer',
                'address_line' => '104 Gomti Nagar Extension',
                'city' => 'Lucknow',
                'district' => 'Lucknow',
                'state' => 'Uttar Pradesh',
                'pin' => '226010',
                'join_date' => date('Y-02-18'),
                'status' => 'active',
            ],
            [
                'membership_id' => "MEM-{$year}-0005",
                'name' => 'Dr. Vikramaditya Rao',
                'email' => 'vikram.rao@example.org',
                'phone' => '9849055678',
                'gender' => 'male',
                'dob' => '1976-12-03',
                'blood_group' => 'O-',
                'occupation' => 'Public Health Researcher',
                'membership_type' => 'Advisory',
                'designation' => 'Advisory Board Member',
                'address_line' => '62 Jubilee Hills Road No. 12',
                'city' => 'Hyderabad',
                'district' => 'Hyderabad',
                'state' => 'Telangana',
                'pin' => '500033',
                'join_date' => date('Y-01-05'),
                'status' => 'active',
            ],
            [
                'membership_id' => "MEM-{$year}-0006",
                'name' => 'Ananya Chatterjee',
                'email' => 'ananya.chatterjee@example.org',
                'phone' => '9830066789',
                'gender' => 'female',
                'dob' => '1998-04-29',
                'blood_group' => 'A-',
                'occupation' => 'Social Work Graduate',
                'membership_type' => 'Regular',
                'designation' => 'Active Volunteer',
                'address_line' => '17 Salt Lake Sector II',
                'city' => 'Kolkata',
                'district' => 'North 24 Parganas',
                'state' => 'West Bengal',
                'pin' => '700091',
                'join_date' => date('Y-m-d'),
                'status' => 'pending',
            ],
        ];

        $find = $pdo->prepare("SELECT id FROM members WHERE email = ? OR membership_id = ? LIMIT 1");
        $insert = $pdo->prepare(
            "INSERT INTO members (
                uuid, membership_id, name, email, phone, gender, dob, blood_group, occupation,
                membership_type, image, password, designation_id, address, address_line, city,
                district, state, pin, join_date, status, email_verified_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );

        $map = [];
        foreach ($members as $idx => $m) {
            $find->execute([$m['email'], $m['membership_id']]);
            $id = $find->fetchColumn();
            if (!$id) {
                $fullAddr = "{$m['address_line']}, {$m['city']}, {$m['state']} - {$m['pin']}";
                $avatar = $assets['member_avatar_' . (($idx % 2) + 1)] ?? null;
                $insert->execute([
                    self::uuid(),
                    $m['membership_id'],
                    $m['name'],
                    $m['email'],
                    $m['phone'],
                    $m['gender'],
                    $m['dob'],
                    $m['blood_group'],
                    $m['occupation'],
                    $m['membership_type'],
                    $avatar,
                    $demoPasswordHash,
                    $designationMap[$m['designation']] ?? null,
                    $fullAddr,
                    $m['address_line'],
                    $m['city'],
                    $m['district'],
                    $m['state'],
                    $m['pin'],
                    $m['join_date'],
                    $m['status'],
                ]);
                $id = $pdo->lastInsertId();
            }
            $map[$m['email']] = (int) $id;
        }
        return $map;
    }

    private static function seedDemoDonors(PDO $pdo): int
    {
        $year = date('Y');
        $donors = [
            ["DNR-{$year}-0001", 'Meera Sundaram', 'meera.sundaram@example.org', '9840112233', '19 Besant Nagar, Chennai, Tamil Nadu 600090', 'individual'],
            ["DNR-{$year}-0002", 'Sahyadri Tech Solutions Pvt. Ltd.', 'csr@sahyadritech.example.com', '02025678910', 'Hinjewadi Phase 2, Pune, Maharashtra 411057', 'corporate'],
            ["DNR-{$year}-0003", 'Dr. Arvind Joshi', 'arvind.joshi@example.org', '9825033445', 'Navrangpura, Ahmedabad, Gujarat 380009', 'individual'],
            ["DNR-{$year}-0004", 'Navjeevan Charitable Trust', 'grants@navjeevantrust.example.org', '02226541230', 'Bandra West, Mumbai, Maharashtra 400050', 'foundation'],
            ["DNR-{$year}-0005", 'Kavita & Rohit Malhotra', 'malhotra.family@example.org', '9811055667', 'Vasant Kunj, New Delhi 110070', 'individual'],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM donors WHERE donor_id = ? OR email = ?");
        $insert = $pdo->prepare(
            "INSERT INTO donors (uuid, donor_id, name, email, phone, address, donor_type, total_donations, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, 'active')"
        );

        $count = 0;
        foreach ($donors as [$did, $name, $email, $phone, $addr, $type]) {
            $check->execute([$did, $email]);
            if ((int) $check->fetchColumn() === 0) {
                $insert->execute([self::uuid(), $did, $name, $email, $phone, $addr, $type]);
                $count++;
            }
        }
        return $count;
    }

    private static function seedDemoBeneficiaries(PDO $pdo, array $assets): int
    {
        $year = date('Y');
        $beneficiaries = [
            ["BEN-{$year}-0001", 'Lakshmi Devi', '2009-05-12', 'female', '9850011001', 'Wai Taluka, Satara', 'Satara', 'Education', date('Y-m-d', strtotime('-150 days'))],
            ["BEN-{$year}-0002", 'Rameshwar Pawar', '1968-09-03', 'male', '9422022002', 'Majalgaon Block, Beed', 'Beed', 'Medical', date('Y-m-d', strtotime('-120 days'))],
            ["BEN-{$year}-0003", 'Sunita Bai Meshram', '1986-02-17', 'female', '9764033003', 'Hinganghat, Wardha', 'Wardha', 'Employment', date('Y-m-d', strtotime('-95 days'))],
            ["BEN-{$year}-0004", 'Aarav Bhosale', '2016-11-21', 'male', '9860044004', 'Jawhar Tribal Block, Palghar', 'Palghar', 'Child Welfare', date('Y-m-d', strtotime('-70 days'))],
            ["BEN-{$year}-0005", 'Abdul Karim Shaikh', '1974-07-08', 'male', '9423055005', 'Akkalkot Road, Solapur', 'Solapur', 'Housing', date('Y-m-d', strtotime('-45 days'))],
            ["BEN-{$year}-0006", 'Shanta Devi Jadhav', '1954-01-19', 'female', '9823066006', 'Sinnar Village, Nashik', 'Nashik', 'Elderly Care', date('Y-m-d', strtotime('-20 days'))],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM beneficiaries WHERE beneficiary_id = ?");
        $insert = $pdo->prepare(
            "INSERT INTO beneficiaries (uuid, beneficiary_id, name, date_of_birth, gender, photo, contact_info, address, district, assistance_type, status, enrolled_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)"
        );

        $count = 0;
        foreach ($beneficiaries as $idx => $b) {
            $check->execute([$b[0]]);
            if ((int) $check->fetchColumn() === 0) {
                $photo = $assets['member_avatar_' . (($idx % 2) + 1)] ?? null;
                $insert->execute([self::uuid(), $b[0], $b[1], $b[2], $b[3], $photo, $b[4], $b[5], $b[6], $b[7], $b[8]]);
                $count++;
            }
        }
        return $count;
    }

    private static function seedDemoProjects(PDO $pdo, array $assets): int
    {
        $projects = [
            [
                'title' => 'Vidya Jyoti Rural Digital Classrooms',
                'slug' => 'vidya-jyoti-rural-digital-classrooms',
                'description' => '<p>Setting up solar-backed smart learning labs with bilingual STEM content, science kits, and library corners across 15 Zilla Parishad schools in Satara and Palghar districts.</p><p>Over 2,400 first-generation learners receive daily interactive math and reading support along with annual school supply kits.</p>',
                'image' => $assets['project_1'],
                'status' => 'ongoing',
                'start_date' => date('Y-m-d', strtotime('-180 days')),
                'end_date' => date('Y-m-d', strtotime('+180 days')),
            ],
            [
                'title' => 'Jal Jeevan Solar Water Kiosks',
                'slug' => 'jal-jeevan-solar-water-kiosks',
                'description' => '<p>Installing 1,000-litre-per-hour solar-powered RO and UV water purification kiosks managed by village women self-help committees in drought-affected villages of Beed and Solapur.</p><p>Each kiosk provides safe drinking water at ₹2 per 20-litre can, drastically reducing waterborne illnesses and daily walking distance for rural women.</p>',
                'image' => $assets['project_2'],
                'status' => 'ongoing',
                'start_date' => date('Y-m-d', strtotime('-120 days')),
                'end_date' => date('Y-m-d', strtotime('+240 days')),
            ],
            [
                'title' => 'Swavalamban Women Tailoring & Micro-Enterprise',
                'slug' => 'swavalamban-women-tailoring-micro-enterprise',
                'description' => '<p>A 12-week certified skill development program equipping 320 rural women in Wardha and Nashik with industrial sewing machines, business bookkeeping training, and direct market linkage for school uniforms and cloth bags.</p>',
                'image' => $assets['project_3'],
                'status' => 'completed',
                'start_date' => date('Y-m-d', strtotime('-300 days')),
                'end_date' => date('Y-m-d', strtotime('-25 days')),
            ],
            [
                'title' => 'Arogya Rath Mobile Primary Health Clinic',
                'slug' => 'arogya-rath-mobile-primary-health-clinic',
                'description' => '<p>Deploying a fully equipped mobile medical van with a doctor, nurse, basic diagnostics, and free maternal-child medicines covering 28 remote hamlets every fortnight.</p>',
                'image' => $assets['project_4'],
                'status' => 'planned',
                'start_date' => date('Y-m-d', strtotime('+20 days')),
                'end_date' => date('Y-m-d', strtotime('+385 days')),
            ],
        ];

        $check = $pdo->prepare("SELECT id FROM projects WHERE slug = ? LIMIT 1");
        $insert = $pdo->prepare(
            "INSERT INTO projects (uuid, title, slug, description, image, status, start_date, end_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $galInsert = $pdo->prepare("INSERT INTO project_gallery (uuid, project_id, image_path) VALUES (?, ?, ?)");

        $count = 0;
        foreach ($projects as $p) {
            $check->execute([$p['slug']]);
            if (!$check->fetchColumn()) {
                $insert->execute([
                    self::uuid(),
                    $p['title'],
                    $p['slug'],
                    $p['description'],
                    $p['image'],
                    $p['status'],
                    $p['start_date'],
                    $p['end_date'],
                ]);
                $projectId = (int) $pdo->lastInsertId();
                if (!empty($assets['gallery_1']) && $count < 2) {
                    $galInsert->execute([self::uuid(), $projectId, $assets['gallery_' . ($count + 1)]]);
                }
                $count++;
            }
        }
        return $count;
    }

    private static function seedDemoCampaigns(PDO $pdo, array $assets): array
    {
        $campaigns = [
            [
                'title' => 'Sponsor School Kits for 500 Rural Students',
                'slug' => 'sponsor-school-kits-for-500-rural-students',
                'description' => 'Help equip 500 tribal and rural children in Palghar and Satara with waterproof school bags, textbooks, geometry sets, and solar study lamps for the academic year.',
                'image' => $assets['campaign_1'],
                'goal_amount' => 250000.00,
                'start_date' => date('Y-m-d', strtotime('-60 days')),
                'end_date' => date('Y-m-d', strtotime('+60 days')),
            ],
            [
                'title' => 'Clean Water Borewell & Filtration for Beed Villages',
                'slug' => 'clean-water-borewell-filtration-beed',
                'description' => 'Fund a community-owned solar RO water purification unit serving 1,200 residents in drought-prone Majalgaon block.',
                'image' => $assets['campaign_2'],
                'goal_amount' => 400000.00,
                'start_date' => date('Y-m-d', strtotime('-45 days')),
                'end_date' => date('Y-m-d', strtotime('+90 days')),
            ],
            [
                'title' => 'Maternal Nutrition & Iron Supplement Drive',
                'slug' => 'maternal-nutrition-iron-supplement-drive',
                'description' => 'Providing monthly nutrition baskets, iron-folic supplements, and antenatal checkups for 200 expectant mothers in remote blocks.',
                'image' => $assets['campaign_3'],
                'goal_amount' => 180000.00,
                'start_date' => date('Y-m-d', strtotime('-30 days')),
                'end_date' => date('Y-m-d', strtotime('+75 days')),
            ],
            [
                'title' => 'Emergency Winter Blankets & Ration Relief',
                'slug' => 'emergency-winter-blankets-ration-relief',
                'description' => 'Distributing warm woollen blankets and 15-day dry ration kits to elderly citizens and migrant daily-wage families.',
                'image' => $assets['campaign_4'],
                'goal_amount' => 150000.00,
                'start_date' => date('Y-m-d', strtotime('-20 days')),
                'end_date' => date('Y-m-d', strtotime('+45 days')),
            ],
        ];

        $check = $pdo->prepare("SELECT id FROM campaigns WHERE slug = ? LIMIT 1");
        $insert = $pdo->prepare(
            "INSERT INTO campaigns (uuid, title, slug, description, image, goal_amount, raised_amount, start_date, end_date, status)
             VALUES (?, ?, ?, ?, ?, ?, 0.00, ?, ?, 'active')"
        );

        $map = [];
        foreach ($campaigns as $c) {
            $check->execute([$c['slug']]);
            $id = $check->fetchColumn();
            if (!$id) {
                $insert->execute([
                    self::uuid(),
                    $c['title'],
                    $c['slug'],
                    $c['description'],
                    $c['image'],
                    $c['goal_amount'],
                    $c['start_date'],
                    $c['end_date'],
                ]);
                $id = $pdo->lastInsertId();
            }
            $map[$c['slug']] = (int) $id;
        }
        return $map;
    }

    private static function seedDemoDonations(PDO $pdo, array $campaignMap, array $memberMap, ?int $adminId): int
    {
        $c1 = $campaignMap['sponsor-school-kits-for-500-rural-students'] ?? null;
        $c2 = $campaignMap['clean-water-borewell-filtration-beed'] ?? null;
        $c3 = $campaignMap['maternal-nutrition-iron-supplement-drive'] ?? null;
        $c4 = $campaignMap['emergency-winter-blankets-ration-relief'] ?? null;

        $m1 = $memberMap['rajesh.kulkarni@example.org'] ?? null;
        $m2 = $memberMap['priya.nair@example.org'] ?? null;
        $m3 = $memberMap['sneha.deshmukh@example.org'] ?? null;

        $donations = [
            ['TXN-DEMO-2026-001', $c1, null, 'Meera Sundaram', 'meera.sundaram@example.org', '9840112233', 'ABCPM1234D', 'Chennai', 'Tamil Nadu', '600090', 25000.00, 'razorpay', 'Supporting school kits for rural students', 'completed', '-140 days'],
            ['TXN-DEMO-2026-002', $c2, null, 'Sahyadri Tech Solutions Pvt. Ltd.', 'csr@sahyadritech.example.com', '02025678910', 'AABCS9087K', 'Pune', 'Maharashtra', '411057', 125000.00, 'bank_transfer', 'CSR grant Q1 for Beed solar water kiosk', 'completed', '-115 days'],
            ['TXN-DEMO-2026-003', $c1, null, 'Dr. Arvind Joshi', 'arvind.joshi@example.org', '9825033445', 'ADEPJ4512L', 'Ahmedabad', 'Gujarat', '380009', 15000.00, 'upi', 'Education empowers generations', 'completed', '-95 days'],
            ['TXN-DEMO-2026-004', $c2, null, 'Navjeevan Charitable Trust', 'grants@navjeevantrust.example.org', '02226541230', 'AAATN6721M', 'Mumbai', 'Maharashtra', '400050', 95000.00, 'bank_transfer', 'Clean drinking water infrastructure grant', 'completed', '-80 days'],
            ['TXN-DEMO-2026-005', $c3, null, 'Kavita & Rohit Malhotra', 'malhotra.family@example.org', '9811055667', 'AFMPM8823Q', 'New Delhi', 'Delhi', '110070', 40000.00, 'cashfree', 'For maternal nutrition kits', 'completed', '-62 days'],
            ['TXN-DEMO-2026-006', $c1, null, 'Sahyadri Tech Solutions Pvt. Ltd.', 'csr@sahyadritech.example.com', '02025678910', 'AABCS9087K', 'Pune', 'Maharashtra', '411057', 75000.00, 'bank_transfer', 'CSR support for Vidya Jyoti school kits', 'completed', '-48 days'],
            ['TXN-DEMO-2026-007', $c4, null, 'Meera Sundaram', 'meera.sundaram@example.org', '9840112233', 'ABCPM1234D', 'Chennai', 'Tamil Nadu', '600090', 18000.00, 'razorpay', 'Winter blankets and ration packets', 'completed', '-33 days'],
            ['TXN-DEMO-2026-008', $c3, null, 'Navjeevan Charitable Trust', 'grants@navjeevantrust.example.org', '02226541230', 'AAATN6721M', 'Mumbai', 'Maharashtra', '400050', 55000.00, 'bank_transfer', 'Maternal healthcare phase-2 grant', 'completed', '-18 days'],
            ['TXN-DEMO-2026-009', $c4, null, 'Dr. Arvind Joshi', 'arvind.joshi@example.org', '9825033445', 'ADEPJ4512L', 'Ahmedabad', 'Gujarat', '380009', 12000.00, 'cashfree', 'Warm wishes for winter drive', 'completed', '-9 days'],
            ['TXN-DEMO-2026-010', null, $m1, 'Rajesh Kulkarni', 'rajesh.kulkarni@example.org', '9822011234', null, 'Pune', 'Maharashtra', '411004', 2000.00, 'upi', 'Monthly Patron Membership Contribution', 'completed', '-5 days'],
            ['TXN-DEMO-2026-011', null, $m2, 'Priya Nair', 'priya.nair@example.org', '9847022345', null, 'Kochi', 'Kerala', '682036', 1000.00, 'razorpay', 'Monthly Life Membership Contribution', 'completed', '-3 days'],
            ['TXN-DEMO-2026-012', $c2, null, 'Suresh Patil', 'suresh.patil@example.org', '9890123456', null, 'Pune', 'Maharashtra', '411030', 5000.00, 'bank_transfer', 'NEFT transfer awaiting confirmation', 'pending', '-1 days'],
            ['TXN-DEMO-2026-013', null, $m3, 'Sneha Deshmukh', 'sneha.deshmukh@example.org', '9765033456', null, 'Nagpur', 'Maharashtra', '440001', 500.00, 'offline', 'Cash membership fee awaiting approval', 'pending', '-1 days'],
            ['TXN-DEMO-2026-014', $c1, null, 'Rohan Gokhale', 'rohan.g@example.org', '9821099887', null, 'Thane', 'Maharashtra', '400601', 2500.00, 'razorpay', 'Test gateway timeout transaction', 'failed', '-12 days'],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM donations WHERE transaction_id = ?");
        $insert = $pdo->prepare(
            "INSERT INTO donations (
                uuid, campaign_id, member_id, donor_name, donor_email, donor_phone, donor_pan,
                donor_city, donor_state, donor_pincode, amount, payment_method, transaction_id,
                message, status, created_by, approved_by, approved_at, is_recurring,
                recurring_frequency, payment_for_date, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        $count = 0;
        foreach ($donations as $d) {
            [$txnId, $cid, $mid, $name, $email, $phone, $pan, $city, $state, $pin, $amt, $method, $msg, $status, $relDate] = $d;
            $check->execute([$txnId]);
            if ((int) $check->fetchColumn() > 0) {
                continue;
            }
            $ts = date('Y-m-d H:i:s', strtotime($relDate));
            $dateOnly = date('Y-m-d', strtotime($relDate));
            $approvedBy = ($status === 'completed') ? $adminId : null;
            $approvedAt = ($status === 'completed') ? $ts : null;
            $isRecurring = $mid ? 1 : 0;
            $freq = $mid ? 'monthly' : null;

            $insert->execute([
                self::uuid(),
                $cid,
                $mid,
                $name,
                $email,
                $phone,
                $pan,
                $city,
                $state,
                $pin,
                $amt,
                $method,
                $txnId,
                $msg,
                $status,
                $adminId,
                $approvedBy,
                $approvedAt,
                $isRecurring,
                $freq,
                $dateOnly,
                $ts,
            ]);
            $count++;
        }

        return $count;
    }

    private static function seedDemoExpenses(PDO $pdo): int
    {
        $expenses = [
            ['Procurement of 250 school kits and solar study lamps (Batch 1)', 68500.00, 'Events', '-110 days', 'bank_transfer', 'Vendor invoice #VK-2041, Satara distribution'],
            ['Solar RO membrane & filtration tank components for Beed Kiosk', 94000.00, 'Maintenance', '-85 days', 'bank_transfer', 'JalShakti Engineers Pvt Ltd invoice'],
            ['Field coordinator & community health worker stipends (Quarter 1)', 48000.00, 'Salaries', '-65 days', 'bank_transfer', '3 field coordinators across Satara & Beed'],
            ['Mobile clinic fuel and rural outreach travel allowance', 14200.00, 'Travel', '-45 days', 'upi', 'Nashik & Palghar block visits'],
            ['Printing of bilingual learning charts and 80G receipt booklets', 9800.00, 'Office Supplies', '-30 days', 'upi', 'Sahyadri Print House, Pune'],
            ['Head office electricity, internet & water utility bills', 6400.00, 'Utilities', '-20 days', 'bank_transfer', 'Monthly office utilities'],
            ['Winter blanket bulk purchase (180 woollen blankets)', 32400.00, 'Events', '-14 days', 'bank_transfer', 'Solapur textile cooperative'],
            ['Annual impact video & awareness campaign outreach', 11500.00, 'Marketing', '-6 days', 'upi', 'Community documentation & social outreach'],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM expenses WHERE description = ?");
        $insert = $pdo->prepare(
            "INSERT INTO expenses (uuid, description, amount, category, expense_date, payment_method, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );

        $count = 0;
        foreach ($expenses as [$desc, $amt, $cat, $relDate, $method, $notes]) {
            $check->execute([$desc]);
            if ((int) $check->fetchColumn() === 0) {
                $insert->execute([
                    self::uuid(),
                    $desc,
                    $amt,
                    $cat,
                    date('Y-m-d', strtotime($relDate)),
                    $method,
                    $notes,
                ]);
                $count++;
            }
        }
        return $count;
    }

    private static function syncDerivedTotals(PDO $pdo): void
    {
        // Recompute raised_amount on all campaigns from completed donations
        $pdo->exec(
            "UPDATE campaigns c SET raised_amount = (
                SELECT COALESCE(SUM(d.amount), 0)
                FROM donations d
                WHERE d.campaign_id = c.id AND d.status = 'completed'
            )"
        );

        // Recompute total_donations on all donors from completed donations matching email/phone
        $pdo->exec(
            "UPDATE donors dn SET total_donations = (
                SELECT COALESCE(SUM(d.amount), 0)
                FROM donations d
                WHERE d.status = 'completed'
                  AND ((dn.email IS NOT NULL AND dn.email != '' AND d.donor_email = dn.email)
                    OR (dn.phone IS NOT NULL AND dn.phone != '' AND d.donor_phone = dn.phone))
            )"
        );
    }

    private static function seedDemoNews(PDO $pdo, array $assets): int
    {
        $articles = [
            [
                'title' => 'Asha Kiran Inaugurates 14th Vidya Jyoti Smart Classroom in Satara',
                'slug' => 'asha-kiran-inaugurates-14th-vidya-jyoti-smart-classroom',
                'content' => '<p>Over 180 students at the Zilla Parishad Primary School in Wai taluka now have access to solar-powered interactive learning tablets, Marathi-English science kits, and a 600-book reading corner.</p><p>Speaking at the launch, teachers noted that student attendance rose by 24% during the pilot term.</p>',
                'image' => $assets['news_1'],
                'rel' => '-35 days',
            ],
            [
                'title' => 'Solar Water ATM Brings Safe Drinking Water to 1,200 Villagers in Beed',
                'slug' => 'solar-water-atm-brings-safe-drinking-water-beed',
                'content' => '<p>Commissioned with CSR support from Sahyadri Tech Solutions, the new 1,000 LPH solar RO kiosk is operated entirely by a five-member local women self-help committee.</p><p>Water quality tests confirm TDS levels well within WHO and BIS drinking water standards.</p>',
                'image' => $assets['news_2'],
                'rel' => '-21 days',
            ],
            [
                'title' => '320 Rural Women Graduate From Swavalamban Tailoring & Enterprise Cohort',
                'slug' => '320-rural-women-graduate-swavalamban-cohort',
                'content' => '<p>Participants from Wardha and Nashik received industrial sewing machines, digital UPI payment onboarding, and initial uniform stitching orders from regional schools.</p><p>Graduates reported earning an average supplemental income of ₹6,500 per month.</p>',
                'image' => $assets['news_3'],
                'rel' => '-10 days',
            ],
            [
                'title' => 'Annual Medical & Vision Screening Camp Serves 420 Families in Nashik',
                'slug' => 'annual-medical-vision-screening-camp-nashik',
                'content' => '<p>A team of six volunteer doctors and nurses conducted free blood pressure, diabetes, hemoglobin, and vision screenings, referring 38 senior citizens for sponsored cataract surgeries.</p>',
                'image' => $assets['news_4'],
                'rel' => '-4 days',
            ],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM news WHERE slug = ?");
        $insert = $pdo->prepare(
            "INSERT INTO news (uuid, title, slug, content, image, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', ?)"
        );

        $count = 0;
        foreach ($articles as $a) {
            $check->execute([$a['slug']]);
            if ((int) $check->fetchColumn() === 0) {
                $insert->execute([
                    self::uuid(),
                    $a['title'],
                    $a['slug'],
                    $a['content'],
                    $a['image'],
                    date('Y-m-d H:i:s', strtotime($a['rel'])),
                ]);
                $count++;
            }
        }
        return $count;
    }

    private static function seedDemoNotices(PDO $pdo): int
    {
        $notices = [
            [
                'title' => 'Annual General Body Meeting & Impact Review',
                'content' => 'All Patron, Life, and Active Members are invited to attend the Annual General Body Meeting on the last Saturday of this month at 11:00 AM (Head Office & Zoom link via member portal).',
                'rel' => '-15 days',
            ],
            [
                'title' => 'Weekend Rural Health Camp — Volunteer Briefing',
                'content' => 'Volunteers assigned to the Palghar mobile health camp are requested to assemble at Pune Head Office by 6:30 AM Saturday with their Member ID Cards.',
                'rel' => '-6 days',
            ],
            [
                'title' => '80G Digital Donation Receipts Now Available Online',
                'content' => 'Members can now download signed 80G tax receipts directly from the Payment History tab inside the Member Panel.',
                'rel' => '-2 days',
            ],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM notices WHERE title = ?");
        $insert = $pdo->prepare(
            "INSERT INTO notices (uuid, title, content, status, created_at) VALUES (?, ?, ?, 'active', ?)"
        );

        $count = 0;
        foreach ($notices as $n) {
            $check->execute([$n['title']]);
            if ((int) $check->fetchColumn() === 0) {
                $insert->execute([
                    self::uuid(),
                    $n['title'],
                    $n['content'],
                    date('Y-m-d H:i:s', strtotime($n['rel'])),
                ]);
                $count++;
            }
        }
        return $count;
    }

    private static function seedDemoCareersAndApplications(PDO $pdo): int
    {
        $careers = [
            [
                'title' => 'Field Program Coordinator — Rural Education',
                'slug' => 'field-program-coordinator-rural-education',
                'description' => '<p>Coordinate daily operations across 15 Vidya Jyoti smart classrooms in Satara district, mentor local teachers, and compile monthly learning outcome reports.</p><ul><li>Graduate in Social Work / Education with 2+ years field experience</li><li>Fluency in Marathi and English</li></ul>',
                'location' => 'Satara, Maharashtra',
                'job_type' => 'Full-time',
                'deadline' => date('Y-m-d', strtotime('+45 days')),
            ],
            [
                'title' => 'Community Health & Nutrition Intern',
                'slug' => 'community-health-nutrition-intern',
                'description' => '<p>Work closely with our maternal nutrition team to conduct household surveys, track hemoglobin/nutrition milestones, and document beneficiary stories.</p>',
                'location' => 'Pune / Palghar, Maharashtra',
                'job_type' => 'Internship',
                'deadline' => date('Y-m-d', strtotime('+30 days')),
            ],
            [
                'title' => 'CSR Partnerships & Fundraising Executive',
                'slug' => 'csr-partnerships-fundraising-executive',
                'description' => '<p>Manage institutional donor relations, prepare CSR project proposals, and coordinate quarterly utilization & impact reports for corporate partners.</p>',
                'location' => 'Pune, Maharashtra (Hybrid)',
                'job_type' => 'Full-time',
                'deadline' => date('Y-m-d', strtotime('+60 days')),
            ],
            [
                'title' => 'Impact Documentation & Media Intern',
                'slug' => 'impact-documentation-media-intern',
                'description' => '<p>Capture field photography, short beneficiary interviews, and monthly newsletter updates showcasing grassroots impact.</p>',
                'location' => 'Remote / Field Travel',
                'job_type' => 'Internship',
                'deadline' => date('Y-m-d', strtotime('+40 days')),
            ],
        ];

        $findCareer = $pdo->prepare("SELECT id FROM careers WHERE slug = ? LIMIT 1");
        $insertCareer = $pdo->prepare(
            "INSERT INTO careers (uuid, title, slug, description, location, job_type, status, deadline) VALUES (?, ?, ?, ?, ?, ?, 'open', ?)"
        );

        $careerIds = [];
        $count = 0;
        foreach ($careers as $c) {
            $findCareer->execute([$c['slug']]);
            $cid = $findCareer->fetchColumn();
            if (!$cid) {
                $insertCareer->execute([
                    self::uuid(),
                    $c['title'],
                    $c['slug'],
                    $c['description'],
                    $c['location'],
                    $c['job_type'],
                    $c['deadline'],
                ]);
                $cid = $pdo->lastInsertId();
                $count++;
            }
            $careerIds[$c['slug']] = (int) $cid;
        }

        $applications = [
            [
                'career_slug' => 'field-program-coordinator-rural-education',
                'name' => 'Prashant Sawant',
                'email' => 'prashant.sawant@example.org',
                'phone' => '9823411223',
                'address' => '21 Shaniwar Peth',
                'district' => 'Satara',
                'city' => 'Satara',
                'pincode' => '415002',
                'state' => 'Maharashtra',
                'cover_letter' => 'Four years of rural education coordination experience across Satara and Sangli zilla parishad schools.',
                'duration' => 'Permanent',
                'stipend' => '₹32,000/month',
                'internship_status' => 'active',
                'completion_date' => null,
                'status' => 'hired',
            ],
            [
                'career_slug' => 'community-health-nutrition-intern',
                'name' => 'Rutuja Kulkarni',
                'email' => 'rutuja.k@example.org',
                'phone' => '9765422334',
                'address' => '8 Kothrud Depot Road',
                'district' => 'Pune',
                'city' => 'Pune',
                'pincode' => '411038',
                'state' => 'Maharashtra',
                'cover_letter' => 'M.Sc. Nutrition student passionate about maternal and child health outreach.',
                'duration' => '3 Months',
                'stipend' => '₹8,000/month',
                'internship_status' => 'completed',
                'completion_date' => date('Y-m-d', strtotime('-7 days')),
                'status' => 'hired',
            ],
            [
                'career_slug' => 'impact-documentation-media-intern',
                'name' => 'Siddharth Menon',
                'email' => 'siddharth.menon@example.org',
                'phone' => '9845033445',
                'address' => '45 Indiranagar 2nd Stage',
                'district' => 'Bengaluru Urban',
                'city' => 'Bengaluru',
                'pincode' => '560038',
                'state' => 'Karnataka',
                'cover_letter' => 'Documentary photography and grassroots storytelling portfolio.',
                'duration' => '6 Months',
                'stipend' => '₹10,000/month',
                'internship_status' => 'active',
                'completion_date' => null,
                'status' => 'hired',
            ],
            [
                'career_slug' => 'csr-partnerships-fundraising-executive',
                'name' => 'Neha Kapoor',
                'email' => 'neha.kapoor@example.org',
                'phone' => '9810544556',
                'address' => '19 Sector 15',
                'district' => 'Gurugram',
                'city' => 'Gurugram',
                'pincode' => '122001',
                'state' => 'Haryana',
                'cover_letter' => 'Managed CSR compliance and donor reporting for two education nonprofits in NCR.',
                'duration' => null,
                'stipend' => null,
                'internship_status' => 'active',
                'completion_date' => null,
                'status' => 'called_for_interview',
            ],
            [
                'career_slug' => 'community-health-nutrition-intern',
                'name' => 'Tanvi Joshi',
                'email' => 'tanvi.joshi@example.org',
                'phone' => '9892055667',
                'address' => '12 Dadar West',
                'district' => 'Mumbai',
                'city' => 'Mumbai',
                'pincode' => '400028',
                'state' => 'Maharashtra',
                'cover_letter' => 'Final-year MSW student eager to contribute to rural maternal health programs.',
                'duration' => null,
                'stipend' => null,
                'internship_status' => 'active',
                'completion_date' => null,
                'status' => 'pending',
            ],
        ];

        $checkApp = $pdo->prepare("SELECT COUNT(*) FROM job_applications WHERE email = ? AND career_id = ?");
        $insertApp = $pdo->prepare(
            "INSERT INTO job_applications (
                uuid, career_id, name, email, phone, address, district, city, pincode, state,
                cover_letter, duration, stipend, internship_status, completion_date, status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );

        foreach ($applications as $app) {
            $cid = $careerIds[$app['career_slug']] ?? null;
            if (!$cid) {
                continue;
            }
            $checkApp->execute([$app['email'], $cid]);
            if ((int) $checkApp->fetchColumn() === 0) {
                $insertApp->execute([
                    self::uuid(),
                    $cid,
                    $app['name'],
                    $app['email'],
                    $app['phone'],
                    $app['address'],
                    $app['district'],
                    $app['city'],
                    $app['pincode'],
                    $app['state'],
                    $app['cover_letter'],
                    $app['duration'],
                    $app['stipend'],
                    $app['internship_status'],
                    $app['completion_date'],
                    $app['status'],
                ]);
                $count++;
            }
        }

        return $count;
    }

    private static function seedDemoPartners(PDO $pdo, array $assets): int
    {
        $partners = [
            ['Sahyadri Tech CSR', $assets['partner_1'], 'https://example.org/sahyadri-csr'],
            ['Navjeevan Charitable Trust', $assets['partner_2'], 'https://example.org/navjeevan'],
            ['Gramin Jal Mission', $assets['partner_3'], 'https://example.org/gramin-jal'],
            ['Vidya Setu Network', $assets['partner_4'], 'https://example.org/vidya-setu'],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM partners WHERE name = ?");
        $insert = $pdo->prepare("INSERT INTO partners (uuid, name, logo, website) VALUES (?, ?, ?, ?)");

        $count = 0;
        foreach ($partners as [$name, $logo, $website]) {
            $check->execute([$name]);
            if ((int) $check->fetchColumn() === 0) {
                $insert->execute([self::uuid(), $name, $logo, $website]);
                $count++;
            }
        }
        return $count;
    }

    private static function seedDemoInquiries(PDO $pdo): int
    {
        $inquiries = [
            ['Nikhil Bhardwaj', 'nikhil.b@example.com', 'Corporate Volunteering Day Proposal', 'Hello team, our Pune engineering group of 25 volunteers would like to participate in a Saturday school-painting or plantation drive next month.', 'unread'],
            ['Dr. Shalini Gokhale', 'shalini.gokhale@example.org', 'Medical Camp Collaboration in Nashik', 'We run a rural ophthalmology clinic and would love to partner with Asha Kiran for your upcoming Nashik screening camp.', 'read'],
            ['Raghavendra Iyer', 'raghav.iyer@example.com', '80G Tax Exemption Inquiry', 'Could you confirm whether CSR contributions for the Jal Jeevan Solar Water Kiosk qualify under Schedule VII?', 'replied'],
        ];

        $check = $pdo->prepare("SELECT COUNT(*) FROM contact_inquiries WHERE email = ? AND subject = ?");
        $insert = $pdo->prepare(
            "INSERT INTO contact_inquiries (uuid, name, email, subject, message, status) VALUES (?, ?, ?, ?, ?, ?)"
        );

        $count = 0;
        foreach ($inquiries as [$name, $email, $subject, $msg, $status]) {
            $check->execute([$email, $subject]);
            if ((int) $check->fetchColumn() === 0) {
                $insert->execute([self::uuid(), $name, $email, $subject, $msg, $status]);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Create crisp vector SVG banners/cards/avatars and valid PDF compliance documents
     * inside storage/uploads/demo/ so all public & admin UI visuals work out-of-the-box.
     */
    private static function createDemoAssets(): array
    {
        $uploadRoot = self::getUploadPath();
        $demoDir = $uploadRoot . 'demo/';
        if (!is_dir($demoDir)) {
            @mkdir($demoDir, 0755, true);
        }

        $assets = [];

        $svgSpecs = [
            'slider_1' => ['slide_education.svg', 1600, 720, '#003566', '#0d9488', 'VIDYA JYOTI', 'Rural Digital Classrooms', '2,400+ First-Generation Learners Empowered'],
            'slider_2' => ['slide_water.svg', 1600, 720, '#0f172a', '#0284c7', 'JAL JEEVAN', 'Solar Village Water Kiosks', 'Safe Drinking Water Across 18 Villages'],
            'slider_3' => ['slide_women.svg', 1600, 720, '#3b0764', '#0d9488', 'SWAVALAMBAN', 'Women Livelihood & Enterprise', '850+ Self-Help Group Artisans'],
            'about_banner' => ['about_banner.svg', 1000, 700, '#003566', '#0d9488', 'SINCE 2016', 'Asha Kiran Welfare Foundation', '14,500+ Lives Impacted Across India'],
            'project_1' => ['project_education.svg', 900, 540, '#1e3a8a', '#0d9488', 'EDUCATION', 'Vidya Jyoti Smart Labs', '15 Rural Schools • Satara & Palghar'],
            'project_2' => ['project_water.svg', 900, 540, '#0c4a6e', '#06b6d4', 'CLEAN WATER', 'Solar RO Water Kiosks', '1,000 LPH • Community Managed'],
            'project_3' => ['project_women.svg', 900, 540, '#581c87', '#14b8a6', 'LIVELIHOOD', 'Swavalamban Tailoring', '320 Graduates • Direct Market Linkage'],
            'project_4' => ['project_health.svg', 900, 540, '#064e3b', '#10b981', 'HEALTHCARE', 'Arogya Rath Clinic', '28 Remote Hamlets Covered'],
            'campaign_1' => ['campaign_kits.svg', 900, 540, '#003566', '#f59e0b', 'CROWDFUNDING', '500 Rural School Kits', 'Goal: ₹2,50,000'],
            'campaign_2' => ['campaign_water.svg', 900, 540, '#0f172a', '#0ea5e9', 'CROWDFUNDING', 'Beed Water Filtration', 'Goal: ₹4,00,000'],
            'campaign_3' => ['campaign_nutrition.svg', 900, 540, '#7c2d12', '#10b981', 'CROWDFUNDING', 'Maternal Nutrition Drive', 'Goal: ₹1,80,000'],
            'campaign_4' => ['campaign_winter.svg', 900, 540, '#1e293b', '#f97316', 'CROWDFUNDING', 'Winter Blanket & Ration', 'Goal: ₹1,50,000'],
            'news_1' => ['news_classroom.svg', 900, 540, '#1e40af', '#0d9488', 'FIELD UPDATE', '14th Smart Lab Opened', 'Wai Taluka, Satara'],
            'news_2' => ['news_water.svg', 900, 540, '#0369a1', '#22c55e', 'IMPACT STORY', 'Beed Solar Water ATM', '1,200 Villagers Served Daily'],
            'news_3' => ['news_women.svg', 900, 540, '#6d28d9', '#ec4899', 'MILESTONE', '320 Women Graduated', 'Swavalamban Livelihood Cohort'],
            'news_4' => ['news_health.svg', 900, 540, '#047857', '#0ea5e9', 'HEALTH CAMP', 'Nashik Eye & Health Camp', '420 Rural Families Screened'],
            'gallery_1' => ['gallery_1.svg', 800, 800, '#003566', '#0d9488', 'GALLERY', 'Smart Classroom Launch', 'Satara District'],
            'gallery_2' => ['gallery_2.svg', 800, 800, '#065f46', '#10b981', 'GALLERY', 'Health Screening Camp', 'Nashik District'],
            'gallery_3' => ['gallery_3.svg', 800, 800, '#0c4a6e', '#38bdf8', 'GALLERY', 'Solar Water Kiosk', 'Beed District'],
            'gallery_4' => ['gallery_4.svg', 800, 800, '#581c87', '#f59e0b', 'GALLERY', 'SHG Artisan Fair', 'Pune Exhibition'],
            'cert_1' => ['cert_12a.svg', 800, 600, '#0f172a', '#d97706', 'SECTION 12A', 'Income Tax Registration', 'AAATA4821KE20184'],
            'cert_2' => ['cert_80g.svg', 800, 600, '#003566', '#0d9488', 'SECTION 80G', '50% Tax Exemption Seal', 'AAATA4821KF20189'],
            'cert_3' => ['cert_csr1.svg', 800, 600, '#1e293b', '#10b981', 'MCA CSR-1', 'CSR & NGO Darpan Valid', 'Reg: CSR00014892'],
            'achieve_1' => ['achieve_impact.svg', 800, 600, '#003566', '#f59e0b', 'MILESTONE', '14,500+ Beneficiaries', 'Verified Since 2016'],
            'achieve_2' => ['achieve_award.svg', 800, 600, '#7c2d12', '#fbbf24', 'AWARD 2025', 'Grassroots Impact Award', 'Rural Water Innovation'],
            'achieve_3' => ['achieve_audit.svg', 800, 600, '#064e3b', '#34d399', 'TRANSPARENCY', '94% Direct Utilization', 'Audited FY 2025-26'],
            'partner_1' => ['partner_sahyadri.svg', 400, 140, '#0f172a', '#0284c7', 'CSR PARTNER', 'SAHYADRI TECH', 'Pune'],
            'partner_2' => ['partner_navjeevan.svg', 400, 140, '#003566', '#0d9488', 'FOUNDATION', 'NAVJEEVAN TRUST', 'Mumbai'],
            'partner_3' => ['partner_gramin.svg', 400, 140, '#064e3b', '#10b981', 'WATER ALLIANCE', 'GRAMIN JAL MISSION', 'Maharashtra'],
            'partner_4' => ['partner_vidya.svg', 400, 140, '#4c1d95', '#8b5cf6', 'EDU NETWORK', 'VIDYA SETU', 'India'],
            'member_avatar_1' => ['avatar_1.svg', 300, 300, '#003566', '#0d9488', 'AK', 'Community Member', 'Verified'],
            'member_avatar_2' => ['avatar_2.svg', 300, 300, '#1e3a8a', '#14b8a6', 'AK', 'Field Volunteer', 'Verified'],
        ];

        foreach ($svgSpecs as $key => [$filename, $w, $h, $c1, $c2, $badge, $title, $subtitle]) {
            $path = $demoDir . $filename;
            $svg = self::renderSvgCard($w, $h, $c1, $c2, $badge, $title, $subtitle);
            if (@file_put_contents($path, $svg) !== false) {
                $assets[$key] = 'demo/' . $filename;
            } else {
                $assets[$key] = null;
            }
        }

        // Generate 2 real PDF compliance documents using PdfGenerator
        $assets['doc_1'] = self::createDemoPdf(
            $demoDir . 'annual-impact-report-2025-26.pdf',
            'demo/annual-impact-report-2025-26.pdf',
            'Annual Impact & Financial Report FY 2025-26',
            [
                'Organization: Asha Kiran Welfare Foundation (Pune, Maharashtra)',
                '12A Reg: AAATA4821KE20184  |  80G Reg: AAATA4821KF20189',
                'Direct Program Utilization: 94% of total charitable disbursements',
                'Education: 2,400+ rural students across 15 Vidya Jyoti Smart Labs',
                'Clean Water: 18 Solar RO Water Kiosks serving 12,000+ villagers',
                'Women Livelihood: 320 Swavalamban tailoring graduates certified',
            ]
        );

        $assets['doc_2'] = self::createDemoPdf(
            $demoDir . 'trust-governance-compliance-charter.pdf',
            'demo/trust-governance-compliance-charter.pdf',
            'Trust Registration & Governance Charter',
            [
                'Legal Entity: Registered Public Charitable Trust (Est. 2016)',
                'PAN: AAATA4821K  |  CSR-1 Reg: CSR00014892  |  FCRA: 083781942',
                'Statutory Audits: Conducted quarterly with annual public disclosures',
                'Board Oversight: Independent 5-member Advisory & Audit Committee',
                'Contact: contact@ashakiranfoundation.org | +91 98204 56789',
            ]
        );

        return $assets;
    }

    private static function renderSvgCard(int $w, int $h, string $c1, string $c2, string $badge, string $title, string $subtitle): string
    {
        $eBadge = htmlspecialchars($badge, ENT_XML1, 'UTF-8');
        $eTitle = htmlspecialchars($title, ENT_XML1, 'UTF-8');
        $eSub = htmlspecialchars($subtitle, ENT_XML1, 'UTF-8');
        $uid = substr(md5($title . $w . $h), 0, 8);

        if ($w === 400 && $h === 140) {
            return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="400" height="140" viewBox="0 0 400 140">
  <defs>
    <linearGradient id="g_{$uid}" x1="0%" y1="0%" x2="100%" y2="100%">
      <stop offset="0%" stop-color="{$c1}"/>
      <stop offset="100%" stop-color="{$c2}"/>
    </linearGradient>
  </defs>
  <rect width="400" height="140" rx="18" fill="url(#g_{$uid})"/>
  <circle cx="355" cy="25" r="45" fill="#ffffff" fill-opacity="0.1"/>
  <text x="200" y="45" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="13" font-weight="700" letter-spacing="2" fill="#e2e8f0">{$eBadge}</text>
  <text x="200" y="84" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="25" font-weight="800" fill="#ffffff">{$eTitle}</text>
  <text x="200" y="112" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="13" fill="#cbd5e1">{$eSub}</text>
</svg>
SVG;
        }

        $titleSize = $w >= 1200 ? 54 : ($w >= 850 ? 36 : 30);
        $subSize = $w >= 1200 ? 24 : 18;
        $badgeSize = $w >= 1200 ? 18 : 14;
        $cy = (int) ($h * 0.48);

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="{$w}" height="{$h}" viewBox="0 0 {$w} {$h}">
  <defs>
    <linearGradient id="g_{$uid}" x1="0%" y1="0%" x2="100%" y2="100%">
      <stop offset="0%" stop-color="{$c1}"/>
      <stop offset="100%" stop-color="{$c2}"/>
    </linearGradient>
  </defs>
  <rect width="{$w}" height="{$h}" fill="url(#g_{$uid})"/>
  <circle cx="{$w}" cy="0" r="{$h}" fill="#ffffff" fill-opacity="0.06"/>
  <circle cx="0" cy="{$h}" r="{$h}" fill="#ffffff" fill-opacity="0.05"/>
  <text x="50%" y="{$cy}" dy="-{$titleSize}" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="{$badgeSize}" font-weight="700" letter-spacing="3" fill="#fde68a">{$eBadge}</text>
  <text x="50%" y="{$cy}" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="{$titleSize}" font-weight="800" fill="#ffffff">{$eTitle}</text>
  <text x="50%" y="{$cy}" dy="{$titleSize}" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="{$subSize}" fill="#e2e8f0">{$eSub}</text>
</svg>
SVG;
    }

    private static function createDemoPdf(string $fullPath, string $relPath, string $title, array $lines): ?string
    {
        if (!class_exists('\\App\\Helpers\\PdfGenerator')) {
            $pdfHelper = __DIR__ . '/PdfGenerator.php';
            if (file_exists($pdfHelper)) {
                require_once $pdfHelper;
            }
        }
        if (!class_exists('\\App\\Helpers\\PdfGenerator')) {
            return null;
        }

        try {
            $pdf = new PdfGenerator();
            $pdf->setTitle($title);
            $pdf->addPage();
            $pdf->filledRect(0, 0, 210, 32, 0, 53, 102);
            $pdf->setTextColor(255, 255, 255);
            $pdf->setFont('Helvetica', 'B', 15);
            $pdf->setXY(15, 11);
            $pdf->cell(180, 10, 'ASHA KIRAN WELFARE FOUNDATION', 0, 1, 'L');

            $pdf->setTextColor(15, 23, 42);
            $pdf->setFont('Helvetica', 'B', 14);
            $pdf->setXY(15, 45);
            $pdf->cell(180, 10, $title, 0, 1, 'L');
            $pdf->line(15, 57, 195, 57);

            $pdf->setFont('Helvetica', '', 11);
            $y = 66;
            foreach ($lines as $line) {
                $pdf->setXY(15, $y);
                $pdf->cell(180, 8, $line, 0, 1, 'L');
                $y += 10;
            }

            $rawPdf = $pdf->getBytes();

            if (!empty($rawPdf) && @file_put_contents($fullPath, $rawPdf) !== false) {
                return $relPath;
            }
        } catch (\Exception $e) {
            return null;
        }
        return null;
    }

    private static function cleanupDemoFiles(): void
    {
        $demoDir = self::getUploadPath() . 'demo';
        if (!is_dir($demoDir)) {
            return;
        }
        $items = @scandir($demoDir);
        if (!$items) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $demoDir . DIRECTORY_SEPARATOR . $item;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($demoDir);
    }
}
