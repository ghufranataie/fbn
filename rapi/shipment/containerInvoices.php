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

    $containerNo  = trim((string)($data['containerNo']  ?? ''));
    $sequenceNo   = trim((string)($data['sequenceNo']   ?? ''));
    // referralCode and perCode are the SAME value in this system —
    // accept either key, prefer whichever was sent.
    $referralCode = trim((string)($data['referralCode'] ?? $data['perCode'] ?? ''));

    if ($containerNo === '' && $sequenceNo === '') {
        http_response_code(400);
        echo json_encode(["msg" => "Bad Request: containerNo or sequenceNo is required"]);
        return;
    }

    // ---------- 1. Resolve container (shippings table) ----------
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
    $shpID = (int)$container['shpID'];

    // Shared container block (reused by the Flutter side)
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

    // ---------- 2. All items in this container (new join chain) ----------
    // shippingItems -> items -> itemReceiving -> accounts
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
            i.itemWeight,
            i.itemCategory,
            i.itemStatus,
            si.shiTotalWeightPrice,
            si.shiTotalCBMPrice,
            si.shiExtraCharges,
            si.shiStatus,
            si.shiEntryDate,
            si.shiUpdatedAt
        FROM shippingItems si
        INNER JOIN items         i  ON i.itemID = si.shiItem
        INNER JOIN itemReceiving ir ON ir.itrID = i.itemHeader
        WHERE si.shiShippingID = :shpID
    ";

    $itemParams = [':shpID' => $shpID];

    // Optional referral / perCode filter (same value, either source)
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

    // ---------- 5. Build invoice per account ----------
    $now = date('Y-m-d H:i:s');
    $invoices = [];

    foreach ($byAccount as $acc => $items) {
        $cust = $customers[$acc] ?? null;
        if (!$cust) continue;

        $totalQty = 0; $totalWeight = 0.0; $totalExtra = 0.0;
        $totalCBMPrice = 0.0; $totalWeightPrice = 0.0; $totalRent = 0.0;
        $referralCodes = [];

        foreach ($items as $it) {
            $totalQty         += (int)$it['qty'];
            $totalWeight      += (float)$it['itemWeight'];
            $totalExtra       += (float)$it['shiExtraCharges'];
            $totalCBMPrice    += (float)$it['shiTotalCBMPrice'];
            $totalWeightPrice += (float)$it['shiTotalWeightPrice'];

            // Prefer CBM price if present, else weight price, plus extra charges
            $lineRent = (float)$it['shiTotalCBMPrice'] > 0
                ? (float)$it['shiTotalCBMPrice'] + (float)$it['shiExtraCharges']
                : (float)$it['shiTotalWeightPrice'] + (float)$it['shiExtraCharges'];
            $totalRent += $lineRent;

            if (!empty($it['referralCode'])) {
                $referralCodes[$it['referralCode']] = true;
            }
        }

        // Compute per-item "itemRent" for downstream consumers
        $cleanItems = array_map(function ($it) {
            $cbmPrice    = (float)$it['shiTotalCBMPrice'];
            $weightPrice = (float)$it['shiTotalWeightPrice'];
            $extra       = (float)$it['shiExtraCharges'];
            $rent        = $cbmPrice > 0 ? $cbmPrice + $extra : $weightPrice + $extra;

            return [
                "shiID"            => (int)$it['shiID'],
                "itemID"           => (int)$it['itemID'],
                "itemName"         => $it['itemName'],
                "itemDescription"  => $it['itemDescription'],
                "qty"              => (int)$it['qty'],
                "length"           => $it['itemLength'],
                "height"           => $it['itemHeight'],
                "width"            => $it['itemWidth'],
                "weight"           => $it['itemWeight'],
                "category"         => $it['itemCategory'],
                "status"           => $it['shiStatus'],
                "referralCode"     => $it['referralCode'],
                "totalWeightPrice" => $it['shiTotalWeightPrice'],
                "totalCBMPrice"    => $it['shiTotalCBMPrice'],
                "extraCharges"     => $it['shiExtraCharges'],
                "itemRent"         => round($rent, 3),
                "entryDate"        => $it['shiEntryDate'],
                "updatedAt"        => $it['shiUpdatedAt'],
            ];
        }, $items);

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
                "weight"       => round($totalWeight, 3),
                "cbmPrice"     => round($totalCBMPrice, 3),
                "weightPrice"  => round($totalWeightPrice, 3),
                "extraCharges" => round($totalExtra, 3),
                "totalRent"    => round($totalRent, 3),
                "currency"     => $cust['currency'],
            ],
            "referralCodes" => array_keys($referralCodes),
            "meta"          => ["generatedAt" => $now],
        ];
    }

    echo json_encode([
        "container" => $containerBlock,
        "filters"   => [
            "referralCode" => $referralCode !== '' ? $referralCode : null,
        ],
        "count"     => count($invoices),
        "invoices"  => $invoices,
        "meta"      => ["generatedAt" => $now],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}