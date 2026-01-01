require_once '../tcpdf/tcpdf.php';

// Validate occupancy
$invoiceMonth = $_GET['month']; // e.g., '2025-06'
$firstDay = $invoiceMonth . '-01';
$lastDay = date('Y-m-t', strtotime($firstDay));

$stmt = $pdo->prepare("
    SELECT t.id, t.move_in_date, t.vacate_date, r.rent_amount, b.water_rate_per_unit
    FROM tenants t
    JOIN rooms r ON t.room_id = r.id
    JOIN buildings b ON r.building_id = b.id
    WHERE t.id = ? AND t.vacate_date IS NULL
");
$stmt->execute([$_GET['tenant_id']]);
$tenant = $stmt->fetch();

if (!$tenant || $firstDay < $tenant['move_in_date'] || ($tenant['vacate_date'] && $lastDay > $tenant['vacate_date'])) {
    die("Invalid invoice period: Tenant not occupied.");
}

// Generate invoice number
$invoiceNumber = 'RMS-' . date('ym') . '-' . str_pad($_GET['tenant_id'], 6, '0', STR_PAD_LEFT);

// Create PDF
$pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
$pdf->SetCreator('Rent IQ Solutions');
$pdf->SetTitle('Invoice - ' . $invoiceNumber);
$pdf->SetMargins(15, 25, 15);
$pdf->SetAutoPageBreak(TRUE, 25);
$pdf->AddPage();

// Header
$pdf->SetFont('', 'B', 16);
$pdf->Cell(0, 10, 'Greenlix Technologies Apartment Manager', 0, 1, 'C');
$pdf->Ln(5);
$pdf->SetFont('', 'B', 12);
$pdf->Cell(0, 8, 'OFFICIAL INVOICE', 0, 1, 'C');
$pdf->Ln(10);

// Invoice details
$html = "
<table>
    <tr>
        <td width='50%'><strong>Invoice No:</strong> $invoiceNumber</td>
        <td><strong>Date:</strong> " . date('F j, Y') . "</td>
    </tr>
</table>
<hr>
";

// Tenant & billing details
$html .= "
<h3>Tenant Details</h3>
<p><strong>Name:</strong> John Doe</p>
<p><strong>Period:</strong> $firstDay to $lastDay</p>

<h3>Charges</h3>
<table border='1' cellpadding='6'>
    <tr><th>Description</th><th>Amount (KES)</th></tr>
    <tr><td>Rent</td><td>" . number_format($tenant['rent_amount'], 2) . "</td></tr>
    <tr><td>Water</td><td>0.00</td></tr>
    <tr><th>Total</th><th>" . number_format($tenant['rent_amount'], 2) . "</th></tr>
</table>
";

$pdf->writeHTML($html, true, false, true, false, '');
$pdf->Output("Invoice_$invoiceNumber.pdf", 'D');