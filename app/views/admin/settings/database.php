<?php require_once 'app/views/admin/layouts/header.php'; ?>
<?php require_once 'app/views/admin/layouts/sidebar.php'; ?>

<div class="page-wrapper">
    <?php require_once 'app/views/admin/layouts/topbar.php'; ?>

    <div class="page-header d-print-none">
        <div class="container-xl">
            <div class="row g-2 align-items-center">
                <div class="col">
                    <div class="mb-1">
                        <ol class="breadcrumb" aria-label="breadcrumbs">
                            <li class="breadcrumb-item small"><a href="<?php echo url('admin/dashboard'); ?>">Home</a></li>
                            <li class="breadcrumb-item small"><a href="<?php echo url('admin/settings/organization'); ?>">Settings</a></li>
                            <li class="breadcrumb-item active small" aria-current="page">Database &amp; Demo Data</li>
                        </ol>
                    </div>
                    <h2 class="page-title fw-bold fs-1">Database &amp; Demo Data</h2>
                    <div class="text-muted mt-1">Manage sample demonstration content or reset your database to a clean baseline state.</div>
                </div>
            </div>
        </div>
    </div>

    <div class="page-body">
        <div class="container-xl">
            <?php if (isset($_SESSION['success'])): ?>
                <div class="alert alert-success alert-dismissible" role="alert">
                    <div class="d-flex">
                        <div>
                            <svg xmlns="http://www.w3.org/2000/svg" class="icon alert-icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M5 12l5 5l10 -10" /></svg>
                        </div>
                        <div><?php echo e($_SESSION['success']); unset($_SESSION['success']); ?></div>
                    </div>
                    <a class="btn-close" data-bs-dismiss="alert" aria-label="close"></a>
                </div>
            <?php endif; ?>

            <?php if (isset($_SESSION['error'])): ?>
                <div class="alert alert-danger alert-dismissible" role="alert">
                    <div class="d-flex">
                        <div>
                            <svg xmlns="http://www.w3.org/2000/svg" class="icon alert-icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 12m-9 0a9 9 0 1 0 18 0a9 9 0 1 0 -18 0" /><path d="M12 9v4" /><path d="M12 16v.01" /></svg>
                        </div>
                        <div><?php echo e($_SESSION['error']); unset($_SESSION['error']); ?></div>
                    </div>
                    <a class="btn-close" data-bs-dismiss="alert" aria-label="close"></a>
                </div>
            <?php endif; ?>

            <div class="row row-cards g-4">
                <!-- Load Demo Data Card -->
                <div class="col-lg-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-status-top bg-primary"></div>
                        <div class="card-header">
                            <h3 class="card-title d-flex align-items-center gap-2">
                                <span class="badge bg-primary-lt text-primary p-2">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="20" height="20" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 6c0 1.657 3.582 3 8 3s8 -1.343 8 -3s-3.582 -3 -8 -3s-8 1.343 -8 3" /><path d="M4 6v6c0 1.657 3.582 3 8 3m8 -3v-6" /><path d="M4 12v6c0 1.657 3.582 3 8 3" /><path d="M19 16v6" /><path d="M22 19l-3 -3l-3 3" /></svg>
                                </span>
                                Load Meaningful Demo Data
                            </h3>
                        </div>
                        <div class="card-body d-flex flex-column">
                            <p class="text-muted">
                                Populate the website and admin dashboard with realistic sample data for <strong>Asha Kiran Welfare Foundation</strong> so you can explore, test, or demonstrate every module immediately.
                            </p>

                            <div class="bg-light rounded p-3 mb-3 small">
                                <div class="fw-bold mb-2 text-dark">Included in Demo Dataset:</div>
                                <div class="row g-2 text-muted">
                                    <div class="col-6">&bull; 4 Rural &amp; Health Projects</div>
                                    <div class="col-6">&bull; 4 Crowdfunding Campaigns</div>
                                    <div class="col-6">&bull; 14 Donations &amp; 8 Expenses</div>
                                    <div class="col-6">&bull; 6 Members &amp; 5 Designations</div>
                                    <div class="col-6">&bull; 5 Donors &amp; 6 Beneficiaries</div>
                                    <div class="col-6">&bull; 4 News &amp; 3 Member Notices</div>
                                    <div class="col-6">&bull; 4 Jobs &amp; 5 Applications</div>
                                    <div class="col-6">&bull; Sliders, Gallery, Certs &amp; PDFs</div>
                                </div>
                                <div class="mt-2 pt-2 border-top text-muted">
                                    <strong>SMTP &amp; Payment Keys:</strong> Existing gateway and email credentials are preserved and never overwritten.
                                    <br><strong>Demo Member Login:</strong> <code>rajesh.kulkarni@example.org</code> / <code>Member@123</code>
                                </div>
                            </div>

                            <form action="<?php echo url('admin/settings/database/demo'); ?>" method="POST" id="demo-seed-form" class="mt-auto">
                                <?php echo csrf_field('admin/settings/database/demo'); ?>

                                <label class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="reset_before_seed" value="1" checked>
                                    <span class="form-check-label fw-medium">Reset existing content before loading demo data <span class="text-muted small">(Recommended)</span></span>
                                </label>

                                <button type="button" class="btn btn-primary w-100" data-bs-toggle="modal" data-bs-target="#modal-confirm-demo">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="icon me-1" width="20" height="20" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 3l8 4.5v9l-8 4.5l-8 -4.5v-9l8 -4.5" /><path d="M12 12l8 -4.5" /><path d="M12 12v9" /><path d="M12 12l-8 -4.5" /></svg>
                                    Load Meaningful Demo Data
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Reset Database Card -->
                <div class="col-lg-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-status-top bg-danger"></div>
                        <div class="card-header">
                            <h3 class="card-title text-danger d-flex align-items-center gap-2">
                                <span class="badge bg-danger-lt text-danger p-2">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="icon" width="20" height="20" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 9v4" /><path d="M10.363 3.591l-8.106 13.534a1.914 1.914 0 0 0 1.636 2.871h16.214a1.914 1.914 0 0 0 1.636 -2.87l-8.106 -13.536a1.914 1.914 0 0 0 -3.274 0z" /><path d="M12 16h.01" /></svg>
                                </span>
                                Reset Database (Danger Zone)
                            </h3>
                        </div>
                        <div class="card-body d-flex flex-column">
                            <p class="text-muted">
                                Permanently deletes all operational records (projects, campaigns, donations, expenses, members, donors, beneficiaries, CMS media, news, notices, careers, inquiries, and audit logs) and resets auto-increment IDs to 1.
                            </p>

                            <div class="alert alert-warning mb-3 small">
                                <strong>Safeguard:</strong> Your currently logged-in Super Admin account and system roles/permissions will remain intact so you are not locked out.
                            </div>

                            <form action="<?php echo url('admin/settings/database/reset'); ?>" method="POST" id="reset-db-form" class="mt-auto">
                                <?php echo csrf_field('admin/settings/database/reset'); ?>

                                <label class="form-check mb-3">
                                    <input class="form-check-input" type="checkbox" name="preserve_settings" value="1" checked>
                                    <span class="form-check-label fw-medium">Keep current Settings (Organization, SMTP, Payment Gateways)</span>
                                </label>

                                <div class="row g-2 mb-3">
                                    <div class="col-sm-6">
                                        <label class="form-label small fw-bold">Type <code>RESET</code> to confirm</label>
                                        <input type="text" name="confirm_text" id="reset-confirm-text" class="form-control" placeholder="RESET" autocomplete="off" required>
                                    </div>
                                    <div class="col-sm-6">
                                        <label class="form-label small fw-bold">Your Admin Password</label>
                                        <input type="password" name="confirm_password" id="reset-confirm-password" class="form-control" placeholder="Enter password" required>
                                    </div>
                                </div>

                                <button type="submit" class="btn btn-danger w-100" id="reset-submit-btn">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="icon me-1" width="20" height="20" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7h16" /><path d="M10 11v6" /><path d="M14 11v6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                    Reset Database Now
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Live Table Row Counts -->
                <div class="col-12">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header">
                            <h3 class="card-title">Current Database Record Overview</h3>
                        </div>
                        <div class="card-body">
                            <div class="row g-3">
                                <?php foreach ($stats as $table => $info): ?>
                                    <div class="col-6 col-sm-4 col-md-3 col-lg-2">
                                        <div class="border rounded p-2 text-center bg-light">
                                            <div class="fs-2 fw-bold <?php echo $info['count'] > 0 ? 'text-primary' : 'text-muted'; ?>">
                                                <?php echo number_format($info['count']); ?>
                                            </div>
                                            <div class="text-muted small text-truncate" title="<?php echo e($info['label']); ?>">
                                                <?php echo e($info['label']); ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Confirm Demo Data Modal -->
<div class="modal modal-blur fade" id="modal-confirm-demo" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered" role="document">
        <div class="modal-content">
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            <div class="modal-status bg-primary"></div>
            <div class="modal-body text-center py-4">
                <svg xmlns="http://www.w3.org/2000/svg" class="icon mb-2 text-primary icon-lg" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 3l8 4.5v9l-8 4.5l-8 -4.5v-9l8 -4.5" /><path d="M12 12l8 -4.5" /><path d="M12 12v9" /><path d="M12 12l-8 -4.5" /></svg>
                <h3>Load Demo Data?</h3>
                <div class="text-muted small">
                    This will populate realistic NGO demo records across projects, campaigns, donations, members, beneficiaries, news, careers, and CMS media.
                </div>
            </div>
            <div class="modal-footer">
                <div class="w-100">
                    <div class="row">
                        <div class="col">
                            <a href="#" class="btn w-100" data-bs-dismiss="modal">Cancel</a>
                        </div>
                        <div class="col">
                            <button type="button" class="btn btn-primary w-100" onclick="document.getElementById('demo-seed-form').submit();">Proceed</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var resetForm = document.getElementById('reset-db-form');
    if (resetForm) {
        resetForm.addEventListener('submit', function(e) {
            var txt = (document.getElementById('reset-confirm-text').value || '').trim().toUpperCase();
            if (txt !== 'RESET') {
                e.preventDefault();
                if (window.showToast) {
                    showToast('Please type RESET in uppercase to confirm.', 'error', 'Confirmation Required');
                } else {
                    alert('Please type RESET to confirm.');
                }
                return;
            }
            if (!confirm('Are you absolutely sure you want to reset the database? This cannot be undone.')) {
                e.preventDefault();
            }
        });
    }
});
</script>

<?php require_once 'app/views/admin/layouts/footer.php'; ?>
