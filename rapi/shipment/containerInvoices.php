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
    // customerCode is perCode OR itrReferalCode (same value in this system)
    $customerCode = trim((string)($data['customerCode'] ?? $data['referralCode'] ?? $data['perCode'] ?? ''));
    // accountNo now means the personal.perID (what itrCustomer actually stores)
    $accountNo    = trim((string)($data['accountNo']    ?? ''));

    if ($containerNo === '' && $sequenceNo === '') {
        http_response_code(400);
        echo json_encode(["msg" => "Bad Request: containerNo or sequenceNo is required"]);
        return;
    }

    // ---------- 1. Resolve container ----------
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

    // ---------- 2. Items in this container ----------
    // Join chain matches your working items.php: si -> items -> itemReceiving -> personal
    $itemSql = "
        SELECT
            si.shiID,
            si.shiShippingID,
            si.shiItem,
            p.perID,
            CONCAT(p.perName, ' ', p.perLastName) AS fullName,
            p.perPhone,
            CASE WHEN ir.itrReferalCode IS NULL OR ir.itrReferalCode = ''
                 THEN p.perCode ELSE ir.itrReferalCode END AS customerCode,
            i.itemName,
            i.itemDescription,
            i.itemUnit,
            i.itemQty,
            i.itemWeight,
            ROUND(i.itemWeight / NULLIF((i.itemLength*i.itemHeight*i.itemWidth)/1000000, 0), 3) AS weightAvg,
            ROUND((i.itemLength*i.itemHeight*i.itemWidth)/1000000, 3) AS unitCBM,
            ROUND(((i.itemLength*i.itemHeight*i.itemWidth)/1000000) * i.itemQty, 3) AS totalCBM,
            si.shiTotalWeightPrice,
            si.shiTotalCBMPrice,
            si.shiExtraCharges,
            CASE WHEN si.shiTotalCBMPrice > 0
                 THEN si.shiTotalCBMPrice + si.shiExtraCharges
                 ELSE si.shiTotalWeightPrice + si.shiExtraCharges
            END AS totalRent,
            si.shiPayReference,
            si.shiStatus,
            si.shiEntryDate,
            si.shiUpdatedAt
        FROM shippingItems si
        INNER JOIN items         i  ON i.itemID = si.shiItem
        INNER JOIN itemReceiving ir ON ir.itrID = i.itemHeader
        INNER JOIN personal      p  ON p.perID  = ir.itrCustomer
        WHERE si.shiShippingID = :shpID
    ";

    $itemParams = [':shpID' => $shpID];

    // Optional accountNo filter (perID — matches itrCustomer)
    if ($accountNo !== '') {
        $itemSql .= " AND p.perID = :acc";
        $itemParams[':acc'] = $accountNo;
    }

    // Optional customerCode filter — matches perCode OR itrReferalCode
    if ($customerCode !== '') {
        $itemSql .= " AND (
                        p.perCode = :code
                        OR ir.itrReferalCode = :code
                      )";
        $itemParams[':code'] = $customerCode;
    }

    $itemSql .= " ORDER BY p.perID, si.shiID";

    $stmtItems = $conn->prepare($itemSql);
    $stmtItems->execute($itemParams);
    $allItems = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

    if (!$allItems) {
        http_response_code(404);
        echo json_encode(["msg" => "Not Found: no items in this container" .
            ($accountNo    !== '' ? " for account {$accountNo}" : "") .
            ($customerCode !== '' ? " matching customerCode '{$customerCode}'" : "")]);
        return;
    }

    // ---------- 3. Group by perID (this is the "account" from itrCustomer) ----------
    $byPerson = [];
    foreach ($allItems as $it) {
        $byPerson[(string)$it['perID']][] = $it;
    }

    // ---------- 4. Person + account details ----------
    $perIDs = array_keys($byPerson);
    $in     = implode(',', array_fill(0, count($perIDs), '?'));
    $stmtCust = $conn->prepare("
        SELECT
            p.perID, p.perCode, p.perName, p.perLastName, p.perPhone, p.perEmail,
            adr.addName AS addressName, adr.addCity AS city,
            adr.addProvince AS province, adr.addCountry AS country,
            adr.addZipCode AS zipCode
        FROM personal p
        LEFT JOIN address adr ON adr.addID = p.perAddress
        WHERE p.perID IN ($in)
    ");
    $stmtCust->execute($perIDs);
    $persons = [];
    foreach ($stmtCust->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $persons[(string)$c['perID']] = $c;
    }

    // ---------- 5. Build invoice per person ----------
    $now = date('Y-m-d H:i:s');
    $invoices = [];

    foreach ($byPerson as $perID => $items) {
        $p = $persons[$perID] ?? null;
        if (!$p) continue;

        $totalRent = 0; $totalQty = 0;
        $totalCbm = 0.0; $totalWeight = 0.0; $totalExtra = 0.0;
        $customerCode = null;

        $cleanItems = [];
        foreach ($items as $it) {
            $totalRent   += (float)$it['totalRent'];
            $totalQty    += (int)$it['itemQty'];
            $totalCbm    += (float)$it['totalCBM'];
            $totalWeight += (float)$it['itemWeight'];
            $totalExtra  += (float)$it['shiExtraCharges'];
            if ($customerCode === null) $customerCode = $it['customerCode'];

            $cleanItems[] = [
                "shiID"              => (int)$it['shiID'],
                "shiShippingID"      => (int)$it['shiShippingID'],
                "shiItem"            => (int)$it['shiItem'],
                "itemName"           => $it['itemName'],
                "itemDescription"    => $it['itemDescription'],
                "itemUnit"           => $it['itemUnit'],
                "itemQty"            => (int)$it['itemQty'],
                "itemWeight"         => $it['itemWeight'],
                "weightAvg"          => $it['weightAvg'],
                "unitCBM"            => $it['unitCBM'],
                "totalCBM"           => $it['totalCBM'],
                "shiTotalWeightPrice"=> $it['shiTotalWeightPrice'],
                "shiTotalCBMPrice"   => $it['shiTotalCBMPrice'],
                "shiExtraCharges"    => $it['shiExtraCharges'],
                "totalRent"          => $it['totalRent'],
                "shiPayReference"    => $it['shiPayReference'] !== null ? (int)$it['shiPayReference'] : null,
                "shiStatus"          => $it['shiStatus'],
                "entryDate"          => $it['shiEntryDate'],
                "updatedAt"          => $it['shiUpdatedAt'],
            ];
        }

        $invoices[] = [
            "customer" => [
                "perID"        => (int)$p['perID'],
                "customerCode" => $customerCode,
                "perCode"      => $p['perCode'],
                "fullName"     => trim(($p['perName'] ?? '') . ' ' . ($p['perLastName'] ?? '')),
                "phone"        => $p['perPhone'],
                "email"        => $p['perEmail'],
                "address" => [
                    "name"     => $p['addressName'],
                    "city"     => $p['city'],
                    "province" => $p['province'],
                    "country"  => $p['country'],
                    "zipCode"  => $p['zipCode'],
                ],
            ],
            "items"  => $cleanItems,
            "totals" => [
                "items"        => count($cleanItems),
                "qty"          => $totalQty,
                "cbm"          => round($totalCbm, 3),
                "weight"       => round($totalWeight, 3),
                "extraCharges" => round($totalExtra, 2),
                "totalRent"    => round($totalRent, 3),
            ],
            "meta" => ["generatedAt" => $now],
        ];
    }

    echo json_encode([
        "container" => $containerBlock,
        "filters"   => [
            "accountNo"    => $accountNo    !== '' ? $accountNo    : null,
            "customerCode" => $customerCode !== '' ? $customerCode : null,
        ],
        "count"     => count($invoices),
        "invoices"  => $invoices,
        "meta"      => ["generatedAt" => $now],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}