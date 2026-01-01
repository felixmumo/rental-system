<?php
require_once '../includes/auth.php';
require_once '../config/db.php';
requireRole(['caretaker']);

// Handle PDF DOWNLOAD
if (isset($_GET['download']) && isset($_GET['tenant_id']) && isset($_GET['month'])) {
    require_once '../tcpdf/tcpdf.php';
    $tenant_id = (int)$_GET['tenant_id'];
    $invoice_month = substr($_GET['month'], 0, 7);
    $firstDay = "$invoice_month-01";

    // Validate tenant
    $stmt = $pdo->prepare("
        SELECT t.id, t.move_in_date, t.vacate_date, r.rent_amount, r.room_code,
               b.name as building_name, b.water_rate_per_unit, u.full_name as tenant_name,
               u.phone
        FROM tenants t
        JOIN users u ON t.user_id = u.id
        JOIN rooms r ON t.room_id = r.id
        JOIN buildings b ON r.building_id = b.id
        JOIN caretaker_buildings cb ON b.id = cb.building_id
        WHERE t.id = ? AND cb.caretaker_id = ? AND t.vacate_date IS NULL
    ");
    $stmt->execute([$tenant_id, $_SESSION['user_id']]);
    $tenant = $stmt->fetch();

    if (!$tenant) die("Access denied.");

    $lastDay = date('Y-m-t', strtotime($firstDay));
    if ($firstDay < $tenant['move_in_date'] || ($tenant['vacate_date'] && $lastDay > $tenant['vacate_date'])) {
        die("Tenant not occupied in this period.");
    }

    // Get or create invoice
    $invCheck = $pdo->prepare("SELECT rent_amount, water_amount, water_rate, total_amount, invoice_number FROM invoices WHERE tenant_id = ? AND invoice_month = ?");
    $invCheck->execute([$tenant_id, $firstDay]);
    $invoice = $invCheck->fetch();

    if ($invoice) {
        $rent_amount = $invoice['rent_amount'];
        $water_amount = $invoice['water_amount'];
        $water_rate_used = $invoice['water_rate'];
        $total = $invoice['total_amount'];
        $invoice_number = $invoice['invoice_number'];
        $units_used = $water_amount > 0 ? ($water_amount / $water_rate_used) : 0;
    } else {
        $water_amount = 0;
        $water_rate_used = $tenant['water_rate_per_unit'];
        $units_used = 0;

        $waterStmt = $pdo->prepare("SELECT units_used FROM water_readings WHERE tenant_id = ? AND reading_month = ?");
        $waterStmt->execute([$tenant_id, $firstDay]);
        $waterReading = $waterStmt->fetch();

        if ($waterReading) {
            $units_used = $waterReading['units_used'];
            $water_amount = $units_used * $water_rate_used;
        }

        $rent_amount = $tenant['rent_amount'];
        $total = $rent_amount + $water_amount;
        $invoice_number = 'RMS-' . date('ym') . '-' . str_pad($tenant_id, 6, '0', STR_PAD_LEFT);

        $invStmt = $pdo->prepare("INSERT INTO invoices (tenant_id, invoice_month, rent_amount, water_amount, water_rate, invoice_number) VALUES (?, ?, ?, ?, ?, ?)");
        $invStmt->execute([$tenant_id, $firstDay, $rent_amount, $water_amount, $water_rate_used, $invoice_number]);
    }

    // Generate PDF
    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->SetCreator('Rent IQ RMS');
    $pdf->SetTitle("Invoice - $invoice_number");
    $pdf->SetMargins(20, 25, 20);
    $pdf->SetAutoPageBreak(TRUE, 25);
    $pdf->AddPage();

    // PDF Content (same as before)
    $pdf->SetFont('helvetica', 'B', 18);
    $pdf->SetTextColor(1, 68, 32);
    $pdf->Cell(0, 10, 'Greenlix Technologies Apartment Manager', 0, 1, 'C');
    $pdf->Ln(3);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Cell(0, 6, 'Rent IQ Solutions Rental Management System', 0, 1, 'C');
    $pdf->Ln(5);

    $pdf->SetFont('helvetica', 'B', 16);
    $pdf->SetFillColor(1, 68, 32);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->Cell(0, 8, 'OFFICIAL INVOICE', 0, 1, 'C', true);
    $pdf->Ln(10);

    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Cell(90, 6, "Invoice Number: $invoice_number", 0, 0);
    $pdf->Cell(90, 6, "Date: " . date('F j, Y'), 0, 1, 'R');
    $pdf->Ln(5);

    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->Cell(0, 7, 'Tenant Details', 0, 1);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 6, "Name: " . htmlspecialchars($tenant['tenant_name']), 0, 1);
    $pdf->Cell(0, 6, "Building: " . htmlspecialchars($tenant['building_name']), 0, 1);
    $pdf->Cell(0, 6, "Room: " . htmlspecialchars($tenant['room_code']), 0, 1);
    $pdf->Cell(0, 6, "Billing Period: " . date('F Y', strtotime($firstDay)), 0, 1);
    $pdf->Ln(8);

    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->Cell(0, 7, 'Bill Descriptives', 0, 1);
    $pdf->Ln(2);
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->SetFillColor(240, 240, 240);
    $pdf->Cell(100, 7, 'DESCRIPTION', 1, 0, 'L', true);
    $pdf->Cell(40, 7, 'AMOUNT (KES)', 1, 1, 'C', true);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(100, 6, 'Rent', 1, 0, 'L');
    $pdf->Cell(40, 6, number_format($rent_amount, 2), 1, 1, 'R');
    $waterText = $water_amount > 0 
        ? "Water (" . number_format($units_used, 2) . " units @ KES " . number_format($water_rate_used, 2) . "/unit)"
        : "Water (No reading recorded)";
    $pdf->Cell(100, 6, $waterText, 1, 0, 'L');
    $pdf->Cell(40, 6, number_format($water_amount, 2), 1, 1, 'R');
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->SetFillColor(230, 245, 230);
    $pdf->Cell(100, 7, 'GRAND TOTAL', 1, 0, 'L', true);
    $pdf->Cell(40, 7, number_format($total, 2), 1, 1, 'R', true);
    $pdf->Ln(8);

    $pdf->SetFont('helvetica', 'B', 12);
    $pdf->Cell(0, 7, 'Payment Status', 0, 1);
    $pdf->SetFont('helvetica', '', 11);
    $pdf->SetTextColor(200, 0, 0);
    $pdf->Cell(0, 6, "UNPAID", 0, 1, 'L');
    $pdf->SetTextColor(0, 0, 0);
    $pdf->Ln(5);

    $pdf->SetFont('helvetica', 'I', 9);
    $pdf->SetTextColor(80, 80, 80);
    $pdf->Cell(0, 5, "• Generated automatically by Rent IQ RMS on " . date('F j, Y \a\t g:i A') . ".", 0, 1);
    $pdf->Cell(0, 5, "• Billing strictly for occupied period.", 0, 1);
    $pdf->Ln(15);
    $pdf->SetFont('helvetica', 'B', 9);
    $pdf->SetTextColor(100, 100, 100);
    $pdf->Cell(0, 5, "Generated on: " . date('Y-m-d H:i:s') . " by Rent IQ RMS", 0, 1, 'C');

    $pdf->Output("Invoice_$invoice_number.pdf", 'D');
    exit();
}

// Fetch tenants
$tenants = $pdo->prepare("
    SELECT t.id, u.full_name, u.phone, r.room_code, b.name as building_name, t.move_in_date
    FROM tenants t
    JOIN users u ON t.user_id = u.id
    JOIN rooms r ON t.room_id = r.id
    JOIN buildings b ON r.building_id = b.id
    JOIN caretaker_buildings cb ON b.id = cb.building_id
    WHERE cb.caretaker_id = ? AND t.vacate_date IS NULL
    ORDER BY b.name, r.room_code
");
$tenants->execute([$_SESSION['user_id']]);
$tenants = $tenants->fetchAll();

$currentMonth = date('Y-m-01');
$invoicedTenants = [];
$invCheck = $pdo->prepare("SELECT tenant_id FROM invoices WHERE invoice_month = ?");
$invCheck->execute([$currentMonth]);
while ($row = $invCheck->fetch()) {
    $invoicedTenants[] = $row['tenant_id'];
}
?>

<?php include '../includes/header.php'; ?>
<?php include '../includes/sidebar.php'; ?>

<div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2>Invoice Management</h2>
    </div>

    <?php if (empty($tenants)): ?>
        <div class="alert alert-info">
            <i class="fas fa-info-circle me-2"></i>No active tenants. Add tenants and assign phone numbers first.
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Tenant</th>
                        <th>Phone</th>
                        <th>Building</th>
                        <th>Room</th>
                        <th>Move-in</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tenants as $t): ?>
                        <tr>
                            <td><?= htmlspecialchars($t['full_name']) ?></td>
                            <td>
                                <?php if ($t['phone']): ?>
                                    <a href="https://wa.me/<?= preg_replace('/^0/', '254', $t['phone']) ?>" target="_blank" class="text-success">
                                        <?= htmlspecialchars($t['phone']) ?>
                                    </a>
                                <?php else: ?>
                                    <span class="text-muted">Not provided</span>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($t['building_name']) ?></td>
                            <td><?= htmlspecialchars($t['room_code']) ?></td>
                            <td><?= $t['move_in_date'] ?></td>
                            <td>
                                <?php if (in_array($t['id'], $invoicedTenants)): ?>
                                    <span class="badge bg-success">Invoiced</span>
                                <?php else: ?>
                                    <span class="badge bg-warning">Pending</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <!-- View Preview -->
                                <button class="btn btn-sm btn-outline-primary me-1" 
                                        data-bs-toggle="modal" data-bs-target="#previewModal"
                                        data-tenant-id="<?= $t['id'] ?>"
                                        data-month="<?= date('Y-m') ?>"
                                        data-phone="<?= $t['phone'] ?? '' ?>">
                                    <i class="fas fa-eye"></i>
                                </button>
                                
                                <!-- Download PDF -->
                                <a href="?download=1&tenant_id=<?= $t['id'] ?>&month=<?= date('Y-m') ?>" 
                                   class="btn btn-sm btn-success me-1">
                                    <i class="fas fa-download"></i>
                                </a>
                                
                                <!-- Share via WhatsApp -->
                                <?php if ($t['phone']): ?>
                                    <a href="https://web.whatsapp.com/send?phone=<?= preg_replace('/^0/', '254', $t['phone']) ?>&text=<?= urlencode("Hello " . $t['full_name'] . ",\n\nPlease find your rent invoice attached.\n\n- Greenlix Technologies") ?>" 
                                       target="_blank" 
                                       class="btn btn-sm btn-success"
                                       title="Share via WhatsApp">
                                        <i class="fab fa-whatsapp"></i>
                                    </a>
                                <?php else: ?>
                                    <button class="btn btn-sm btn-secondary" disabled title="No phone number">
                                        <i class="fab fa-whatsapp"></i>
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<!-- Invoice Preview Modal -->
<div class="modal fade" id="previewModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Invoice Preview</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="invoicePreviewContent">
                <div class="text-center py-4">
                    <div class="spinner-border text-primary" role="status">
                        <span class="visually-hidden">Loading...</span>
                    </div>
                    <p class="mt-2">Loading invoice preview...</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <a href="#" id="modalDownloadBtn" class="btn btn-success">
                    <i class="fas fa-download me-1"></i> Download
                </a>
                <a href="#" id="modalWhatsAppBtn" class="btn btn-success" target="_blank">
                    <i class="fab fa-whatsapp me-1"></i> Share
                </a>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const previewModal = document.getElementById('previewModal');
    previewModal.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        const tenantId = button.getAttribute('data-tenant-id');
        const month = button.getAttribute('data-month');
        const phone = button.getAttribute('data-phone');
        const formattedPhone = phone ? phone.replace(/^0/, '254') : '';

        // Update modal buttons
        document.getElementById('modalDownloadBtn').href = `?download=1&tenant_id=${tenantId}&month=${month}`;
        if (formattedPhone) {
            const waBtn = document.getElementById('modalWhatsAppBtn');
            waBtn.href = `https://web.whatsapp.com/send?phone=${formattedPhone}&text=${encodeURIComponent("Hello, please find your rent invoice attached. - Greenlix Technologies")}`;
            waBtn.classList.remove('disabled');
            waBtn.removeAttribute('disabled');
        } else {
            document.getElementById('modalWhatsAppBtn').classList.add('disabled');
            document.getElementById('modalWhatsAppBtn').setAttribute('disabled', 'true');
        }

        // Load preview via AJAX (using inline PHP to avoid extra file)
        fetch(`invoices.php?ajax=preview&tenant_id=${tenantId}&month=${month}`, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(response => response.text())
        .then(html => {
            document.getElementById('invoicePreviewContent').innerHTML = html;
        })
        .catch(() => {
            document.getElementById('invoicePreviewContent').innerHTML = '<div class="alert alert-danger">Failed to load preview.</div>';
        });
    });
});

// Handle AJAX preview request
<?php if (isset($_GET['ajax']) && $_GET['ajax'] === 'preview'): ?>
{
    $tenant_id = (int)($_GET['tenant_id'] ?? 0);
    $invoice_month = substr($_GET['month'] ?? date('Y-m'), 0, 7);
    $firstDay = "$invoice_month-01";

    $stmt = $pdo->prepare("
        SELECT t.id, t.move_in_date, t.vacate_date, r.rent_amount, r.room_code,
               b.name as building_name, b.water_rate_per_unit, u.full_name as tenant_name
        FROM tenants t
        JOIN users u ON t.user_id = u.id
        JOIN rooms r ON t.room_id = r.id
        JOIN buildings b ON r.building_id = b.id
        JOIN caretaker_buildings cb ON b.id = cb.building_id
        WHERE t.id = ? AND cb.caretaker_id = ? AND t.vacate_date IS NULL
    ");
    $stmt->execute([$tenant_id, $_SESSION['user_id']]);
    $tenant = $stmt->fetch();

    if ($tenant) {
        $lastDay = date('Y-m-t', strtotime($firstDay));
        if ($firstDay >= $tenant['move_in_date'] && (!$tenant['vacate_date'] || $lastDay <= $tenant['vacate_date'])) {
            // Get invoice data
            $invCheck = $pdo->prepare("SELECT rent_amount, water_amount, water_rate, total_amount, invoice_number FROM invoices WHERE tenant_id = ? AND invoice_month = ?");
            $invCheck->execute([$tenant_id, $firstDay]);
            $invoice = $invCheck->fetch();

            if (!$invoice) {
                $water_amount = 0;
                $water_rate_used = $tenant['water_rate_per_unit'];
                $units_used = 0;
                $waterStmt = $pdo->prepare("SELECT units_used FROM water_readings WHERE tenant_id = ? AND reading_month = ?");
                $waterStmt->execute([$tenant_id, $firstDay]);
                $waterReading = $waterStmt->fetch();
                if ($waterReading) {
                    $units_used = $waterReading['units_used'];
                    $water_amount = $units_used * $water_rate_used;
                }
                $rent_amount = $tenant['rent_amount'];
                $total = $rent_amount + $water_amount;
                $invoice_number = 'RMS-' . date('ym') . '-' . str_pad($tenant_id, 6, '0', STR_PAD_LEFT);
            } else {
                $rent_amount = $invoice['rent_amount'];
                $water_amount = $invoice['water_amount'];
                $water_rate_used = $invoice['water_rate'];
                $total = $invoice['total_amount'];
                $invoice_number = $invoice['invoice_number'];
                $units_used = $water_amount > 0 ? ($water_amount / $water_rate_used) : 0;
            }

            // Output preview HTML
            echo '<style>.invoice-preview{font-family:Arial,sans-serif;max-width:800px;margin:0 auto;}.invoice-header{text-align:center;margin-bottom:20px;}.invoice-header h2{color:#014420;margin:10px 0;}.invoice-title{background:#014420;color:white;padding:8px;text-align:center;font-weight:bold;margin:15px 0;}.invoice-details{display:flex;justify-content:space-between;margin-bottom:20px;}.billing-table{width:100%;border-collapse:collapse;margin:15px 0;}.billing-table th,.billing-table td{border:1px solid #ddd;padding:8px;text-align:left;}.billing-table th{background:#f0f0f0;}.grand-total{font-weight:bold;background:#e6f2e6;}.unpaid-badge{color:#a9282c;font-weight:bold;font-size:1.1em;margin:10px 0;}.footer-notes{font-size:0.85em;color:#666;margin-top:20px;line-height:1.4;}</style>';
            echo '<div class="invoice-preview">';
            echo '<div class="invoice-header"><h2>Greenlix Technologies Apartment Manager</h2><p>Rent IQ Solutions Rental Management System</p></div>';
            echo '<div class="invoice-title">OFFICIAL INVOICE</div>';
            echo '<div class="invoice-details"><div><strong>Invoice No:</strong> ' . htmlspecialchars($invoice_number) . '</div><div><strong>Date:</strong> ' . date('F j, Y') . '</div></div>';
            echo '<div class="tenant-details"><h5 style="margin-bottom:10px;">Tenant Details</h5>';
            echo '<p><strong>Name:</strong> ' . htmlspecialchars($tenant['tenant_name']) . '</p>';
            echo '<p><strong>Building:</strong> ' . htmlspecialchars($tenant['building_name']) . '</p>';
            echo '<p><strong>Room:</strong> ' . htmlspecialchars($tenant['room_code']) . '</p>';
            echo '<p><strong>Billing Period:</strong> ' . date('F Y', strtotime($firstDay)) . '</p></div>';
            echo '<h5 style="margin:15px 0;">Bill Descriptives</h5>';
            echo '<table class="billing-table"><thead><tr><th style="width:70%;">DESCRIPTION</th><th>AMOUNT (KES)</th></tr></thead><tbody>';
            echo '<tr><td>Rent</td><td>' . number_format($rent_amount, 2) . '</td></tr>';
            if ($water_amount > 0) {
                echo '<tr><td>Water (' . number_format($units_used, 2) . ' units @ KES ' . number_format($water_rate_used, 2) . '/unit)</td><td>' . number_format($water_amount, 2) . '</td></tr>';
            } else {
                echo '<tr><td>Water (No reading recorded)</td><td>0.00</td></tr>';
            }
            echo '<tr class="grand-total"><td>GRAND TOTAL</td><td>' . number_format($total, 2) . '</td></tr></tbody></table>';
            echo '<div class="unpaid-badge">UNPAID</div>';
            echo '<div class="footer-notes">• Generated automatically by Rent IQ RMS on ' . date('F j, Y \a\t g:i A') . '.<br>• Water charge = (Current - Previous) × Building Water Rate.<br>• Billing strictly for occupied period.<br>• Payment due within 7 days.</div>';
            echo '<div style="text-align:center;margin-top:20px;font-size:0.85em;color:#888;">Generated on: ' . date('Y-m-d H:i:s') . ' by Rent IQ RMS</div>';
            echo '</div>';
            exit();
        }
    }
    echo '<div class="alert alert-warning">Tenant not occupied in this period.</div>';
    exit();
}
<?php endif; ?>
</script>

<?php include '../includes/footer.php'; ?>