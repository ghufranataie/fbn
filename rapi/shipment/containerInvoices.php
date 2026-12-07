<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once "../db.php";
require_once "../functions.php";

$db   = new Database();
$conn = $db->getConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["message" => "Method Not Allowed"]);
    exit;
}

getContainerInvoices();

function getContainerInvoices() {
    global $conn;

    $raw  = file_get_contents("php://input");
    $data = json_decode($raw, true);

    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(["msg" => "Bad Request: invalid JSON body"]);
        return;
    }

    // --- Client-facing filters only ---
    $containerNo  = trim((string)($data['containerNo']  ?? ''));
    $sequenceNo   = trim((string)($data['sequenceNo']   ?? ''));
    $accountNo    = trim((string)($data['accountNo']    ?? ''));
    // referralCode and perCode are the SAME value in this system
    $referralCode = trim((string)($data['referralCode'] ?? $data['perCode'] ?? ''));

    if ($containerNo === '' && $sequenceNo === '') {
        http_response_code(400);
        echo json_encode(["msg" => "Bad Request: containerNo or sequenceNo is required"]);
        return;
    }

    // ---------- 1. Resolve container by containerNo / sequenceNo ----------
    $where = []; $params = [];
    if ($containerNo !== '') { $where[] = "s.shpContainerNo = :c"; $params[':c'] = $containerNo; }
    if ($sequenceNo  !== '') { $where[] = "s.shpSequenceNo  = :s"; $params[':s'] = $sequenceNo; }

    $stmtCont = $conn->prepare("
        SELECT s.shpID, s.shpPortName, s.shpContainerNo, s.shpSequenceNo,
               s.shpLoadingDate, s.shpUnloadingDate, s.shpDescription,
               s.shpEntryDate, s.shpStatus, u.usrName AS createdByName
        FROM shippings s
        LEFT JOIN users u ON u.usrID = s.shpCreatedBy
        WHERE " . implode(' AND ', $where) . "
        ORDER BY s.shpID DESC LIMIT 1
    ");
    $stmtCont->execute($params);
    $container = $stmtCont->fetch(PDO::FETCH_ASSOC);

    if (!$container) {
        http_response_code(404);
        echo json_encode(["msg" => "Not Found: no matching container"]);
        return;
    }
    $shpID = (int)$container['shpID'];   // derived from containerNo — not a client filter

    $containerBlock = [
        "shpID"         => $shpID,
        "portName"      => $container['shpPortName'],
        "containerNo"   => $container['shpContainerNo'],
        "sequenceNo"    => $container['shpSequenceNo'],
        "loadingDate"   => $container['shpLoadingDate'],
        "unloadingDate" => $container['shpUnloadingDate'],
        "description"   => $container['shpDescription'],
        "status"        => $container['shpStatus'],
        "entryDate"     => $container['shpEntryDate'],
        "createdBy"     => $container['createdByName'],
    ];

    // ---------- 2. Items in this container (new join chain) ----------
    // shippingItems -> items -> itemReceiving
    $itemSql = "
        SELECT
            ir.itrCustomer                     AS accountNo,
            ir.itrReferalCode                  AS referralCode,
            si.shiID                           AS shiID,
            si.shiItem                         AS itemID,
            i.itemName,
            i.itemDescription,
            i.itemQty                          AS qty,
            i.itemLength,
            i.itemHeight,
            i.itemWidth,
            i.itemWeight                       AS weight,
            i.itemCategory,
            i.itemStatus,
            si.shiTotalWeightPrice,
            si.shiTotalCBMPrice,
            si.shiExtraCharges                 AS extraCharges,
            si.shiStatus                       AS status,
            si.shiEntryDate                    AS entryDate,
            si.shiUpdatedAt                    AS updatedAt
        FROM shippingItems si
        INNER JOIN items         i  ON i.itemID = si.shiItem
        INNER JOIN itemReceiving ir ON ir.itrID = i.itemHeader
        WHERE si.shiShippingID = :shpID
    ";

    $itemParams = [':shpID' => $shpID];

    // Optional accountNo filter (matches itemReceiving.itrCustomer)
    if ($accountNo !== '') {
        $itemSql .= " AND ir.itrCustomer = :acc";
        $itemParams[':acc'] = $accountNo;
    }

    // Optional referral/perCode filter (same value, either source)
    if ($referralCode !== '') {
        $itemSql .= " AND (
                        ir.itrReferalCode = :ref
                        OR ir.itrCustomer IN (
                            SELECT ad.actAccount
                            FROM personal per
                            INNER JOIN accountDetails ad ON ad.actSignatory = per.perID
                            WHERE per.perCode = :pcode
                        )
                      )";
        $itemParams[':ref']   = $referralCode;
        $itemParams[':pcode'] = $referralCode;
    }

    $itemSql .= " ORDER BY ir.itrCustomer, si.shiID";

    $stmtItems = $conn->prepare($itemSql);
    $stmtItems->execute($itemParams);
    $allItems = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

    if (!$allItems) {
        http_response_code(404);
        echo json_encode(["msg" => "Not Found: no items in this container" .
            ($accountNo !== ''    ? " for account {$accountNo}" : "") .
            ($referralCode !== '' ? " matching referral/perCode '{$referralCode}'" : "")]);
        return;
    }

    // ---------- 3. Group items by accountNo ----------
    $byAccount = [];
    foreach ($allItems as $it) {
        $byAccount[(string)$it['accountNo']][] = $it;
    }

    // ---------- 4. Customer headers ----------
    $accounts = array_keys($byAccount);
    $in       = implode(',', array_fill(0, count($accounts), '?'));
    $stmtCust = $conn->prepare("
        SELECT
            ac.accNumber AS accountNo, ac.accName AS accountName,
            ad.actCurrency AS currency, ad.actCreditLimit AS creditLimit,
            per.perID AS personID, per.perCode AS personCode,
            per.perName AS firstName, per.perLastName AS lastName,
            per.perPhone AS phone, per.perEmail AS email,
            adr.addName AS addressName, adr.addCity AS city,
            adr.addProvince AS province, adr.addCountry AS country,
            adr.addZipCode AS zipCode
        FROM accounts ac
        LEFT JOIN accountDetails ad  ON ad.actAccount = ac.accNumber
        LEFT JOIN personal       per ON per.perID     = ad.actSignatory
        LEFT JOIN address        adr ON adr.addID     = per.perAddress
        WHERE ac.accNumber IN ($in)
    ");
    $stmtCust->execute($accounts);
    $customers = [];
    foreach ($stmtCust->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $customers[(string)$c['accountNo']] = $c;
    }

    // ---------- 5. Build invoice per account (original output shape) ----------
    $now = date('Y-m-d H:i:s');
    $invoices = [];

    foreach ($byAccount as $acc => $items) {
        $cust = $customers[$acc] ?? null;
        if (!$cust) continue;

        $totalRent = 0; $totalQty = 0;
        $totalCbm = 0.0; $totalWeight = 0.0; $totalExtra = 0.0;

        $cleanItems = [];
        foreach ($items as $it) {
            // CBM no longer stored — derive from L×W×H×qty (cm → m³).
            // If your dimensions are already in metres, remove the / 1000000.
            $cbm = 0.0;
            if ($it['itemLength'] !== null && $it['itemWidth'] !== null && $it['itemHeight'] !== null) {
                $cbm = ((float)$it['itemLength'] * (float)$it['itemWidth'] * (float)$it['itemHeight'] * (int)$it['qty']) / 1000000;
            }

            $cbmPrice    = (float)$it['shiTotalCBMPrice'];
            $weightPrice = (float)$it['shiTotalWeightPrice'];
            $extra       = (float)$it['extraCharges'];
            // itemRent = prefer CBM price if present, else weight price, + extra
            $itemRent    = $cbmPrice > 0 ? $cbmPrice + $extra : $weightPrice + $extra;

            $totalRent   += $itemRent;
            $totalQty    += (int)$it['qty'];
            $totalCbm    += $cbm;
            $totalWeight += (float)$it['weight'];
            $totalExtra  += $extra;

            $cleanItems[] = [
                "shiID"             => (int)$it['shiID'],
                "shpItmId"          => (int)$it['shiID'],          // kept for Flutter compatibility
                "itemID"            => (int)$it['itemID'],
                "itemName"          => $it['itemName'],
                "itemDescription"   => $it['itemDescription'],
                "qty"               => (int)$it['qty'],
                "cbm"               => round($cbm, 4),
                "weight"            => $it['weight'],
                "weightAVG"         => $cbm > 0 ? round(((float)$it['weight']) / $cbm, 3) : 0,
                "ratePerCbm"        => $cbmPrice,
                "ratePerWeight"     => $weightPrice,
                "extraCharges"      => $extra,
                "itemRent"          => round($itemRent, 3),
                "status"            => $it['status'],
                "referralCode"      => $it['referralCode'],
                "entryDate"         => $it['entryDate'],
                "updatedAt"         => $it['updatedAt'],
            ];
        }

        $invoices[] = [
            "customer" => [
                "accountNo"   => (int)$cust['accountNo'],
                "accountName" => $cust['accountName'],
                "currency"    => $cust['currency'],
                "creditLimit" => $cust['creditLimit'],
                "person" => [
                    "id"       => $cust['personID'],
                    "code"     => $cust['personCode'],
                    "fullName" => trim(($cust['firstName'] ?? '') . ' ' . ($cust['lastName'] ?? '')),
                    "phone"    => $cust['phone'],
                    "email"    => $cust['email'],
                ],
                "address" => [
                    "name"     => $cust['addressName'],
                    "city"     => $cust['city'],
                    "province" => $cust['province'],
                    "country"  => $cust['country'],
                    "zipCode"  => $cust['zipCode'],
                ],
            ],
            "items"  => $cleanItems,
            "totals" => [
                "items"        => count($cleanItems),
                "qty"          => $totalQty,
                "cbm"          => round($totalCbm, 4),
                "weight"       => round($totalWeight, 3),
                "extraCharges" => round($totalExtra, 2),
                "totalRent"    => round($totalRent, 2),
                "currency"     => $cust['currency'],
            ],
            "meta" => ["generatedAt" => $now],
        ];
    }

    echo json_encode([
        "container" => $containerBlock,
        "filters"   => [
            "accountNo"    => $accountNo    !== '' ? $accountNo    : null,
            "referralCode" => $referralCode !== '' ? $referralCode : null,
        ],
        "count"     => count($invoices),
        "invoices"  => $invoices,
        "meta"      => ["generatedAt" => $now],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}