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
    $accountNo    = trim((string)($data['accountNo']    ?? ''));
    $customerCode = trim((string)(
        $data['customerCode'] ?? $data['referralCode'] ?? $data['perCode'] ?? ''
    ));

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
        "shpId"         => $shpID,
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

    // ---------- 2. Pull items ----------
    $itemSql = "
        SELECT
            si.shiID,
            si.shiItem,
            si.shiTotalWeightPrice,
            si.shiTotalCBMPrice,
            si.shiExtraCharges,
            si.shiPayReference,
            si.shiStatus,
            si.shiEntryDate,
            si.shiUpdatedAt,

            i.itemName,
            i.itemDescription,
            i.itemUnit,
            i.itemQty,
            i.itemWeight,
            ROUND(i.itemWeight / NULLIF((i.itemLength*i.itemHeight*i.itemWidth)/1000000, 0), 3) AS weightAvg,
            ROUND((i.itemLength*i.itemHeight*i.itemWidth)/1000000, 3) AS unitCBM,
            ROUND(((i.itemLength*i.itemHeight*i.itemWidth)/1000000) * i.itemQty, 3) AS totalCBM,

            p.perID,
            p.perCode,
            p.perName,
            p.perLastName,
            p.perPhone,
            p.perEmail,

            ir.itrReferalCode,
            CASE WHEN ir.itrReferalCode IS NULL OR ir.itrReferalCode = ''
                 THEN p.perCode ELSE ir.itrReferalCode END AS customerCode,

            adr.addName, adr.addCity, adr.addProvince, adr.addCountry, adr.addZipCode,

            ac.accNumber AS accountNo,
            ac.accName   AS accountName,
            ad.actCurrency     AS currency,
            ad.actCreditLimit  AS creditLimit
        FROM shippingItems si
        INNER JOIN items         i   ON i.itemID = si.shiItem
        INNER JOIN itemReceiving ir  ON ir.itrID = i.itemHeader
        INNER JOIN personal      p   ON p.perID  = ir.itrCustomer
        LEFT  JOIN address       adr ON adr.addID = p.perAddress
        LEFT  JOIN accountDetails ad ON ad.actSignatory = p.perID
        LEFT  JOIN accounts       ac ON ac.accNumber    = ad.actAccount
        WHERE si.shiShippingID = :shpID
    ";

    $itemParams = [':shpID' => $shpID];

    if ($accountNo !== '') {
        $itemSql .= " AND ac.accNumber = :acc";
        $itemParams[':acc'] = $accountNo;
    }

    // customerCode is an OPTIONAL filter — when blank, no code filter at all
    if ($customerCode !== '') {
        $itemSql .= " AND (
                        ir.itrReferalCode = :code
                        OR ( (ir.itrReferalCode IS NULL OR ir.itrReferalCode = '') AND p.perCode = :code )
                      )";
        $itemParams[':code'] = $customerCode;
    }

    $itemSql .= " ORDER BY p.perID, customerCode, si.shiID";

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

    // ---------- 3. Decide grouping key ----------
    // - accountNo given, no customerCode  → merge all codes into ONE invoice per account
    // - both given                        → one invoice (filter already narrowed)
    // - neither (or only container)       → split per (perID, customerCode)
    $groupByAccountOnly = ($accountNo !== '' && $customerCode === '');
    $groupByNone        = ($accountNo === '' && $customerCode === '');

    $groups = [];
    foreach ($allItems as $it) {
        if ($groupByAccountOnly) {
            $key = 'acc|' . ($it['accountNo'] ?? $it['perID']);   // merge all codes
        } elseif ($groupByNone) {
            $key = 'split|' . $it['perID'] . '|' . ($it['customerCode'] ?? '');
        } else {
            $key = 'one|' . $it['perID'] . '|' . ($it['customerCode'] ?? '');  // single
        }

        if (!isset($groups[$key])) {
            $groups[$key] = ['meta' => $it, 'items' => []];
        }
        $groups[$key]['items'][] = $it;
    }

    // ---------- 4. Build invoices ----------
    $now = date('Y-m-d H:i:s');
    $invoices = [];

    foreach ($groups as $group) {
        $head  = $group['meta'];
        $items = $group['items'];

        $totalRent = 0; $totalQty = 0;
        $totalCbm = 0.0; $totalWeight = 0.0; $totalExtra = 0.0;

        $flatItems = [];
        foreach ($items as $it) {
            $cbmPrice    = (float)$it['shiTotalCBMPrice'];
            $weightPrice = (float)$it['shiTotalWeightPrice'];
            $extra       = (float)$it['shiExtraCharges'];
            $itemRent    = $cbmPrice > 0 ? $cbmPrice + $extra : $weightPrice + $extra;

            $totalRent   += $itemRent;
            $totalQty    += (int)$it['itemQty'];
            $totalCbm    += (float)$it['totalCBM'];
            $totalWeight += (float)$it['itemWeight'];
            $totalExtra  += $extra;

            $flatItems[] = [
                "shpItmId"         => (int)$it['shiID'],
                "itemDescription"  => $it['itemDescription'] !== '' && $it['itemDescription'] !== null
                                        ? $it['itemDescription']
                                        : $it['itemName'],
                "qty"              => (int)$it['itemQty'],
                "cbm"              => (float)$it['totalCBM'],
                "weight"           => (float)$it['itemWeight'],
                "weightAVG"        => (float)$it['weightAvg'],
                "ratePerCbm"       => $cbmPrice,
                "ratePerWeight"    => $weightPrice,
                "extraCharges"     => $extra,
                "itemRent"         => round($itemRent, 3),
                "status"           => $it['shiStatus'],
                "entryDate"        => $it['shiEntryDate'],
                "updatedAt"        => $it['shiUpdatedAt'],
            ];
        }

        // When grouped by account only, the "code" is ambiguous — emit a
        // combined label so the PDF filename stays meaningful.
        $groupCode = $head['customerCode'];
        if ($groupByAccountOnly) {
            $codes = [];
            foreach ($items as $it) {
                if (!empty($it['customerCode'])) $codes[$it['customerCode']] = true;
            }
            $groupCode = implode('+', array_keys($codes));
        }

        $invoices[] = [
            "customer" => [
                "accountNo"   => $head['accountNo'] !== null ? (int)$head['accountNo'] : (int)$head['perID'],
                "accountName" => $head['accountName'] ?? trim(($head['perName'] ?? '') . ' ' . ($head['perLastName'] ?? '')),
                "currency"    => $head['currency'],
                "creditLimit" => (float)($head['creditLimit'] ?? 0),
                "person" => [
                    "id"       => (int)$head['perID'],
                    "code"     => $groupCode,
                    "fullName" => trim(($head['perName'] ?? '') . ' ' . ($head['perLastName'] ?? '')),
                    "phone"    => $head['perPhone'],
                    "email"    => $head['perEmail'],
                ],
                "address" => [
                    "name"     => $head['addName'],
                    "city"     => $head['addCity'],
                    "province" => $head['addProvince'],
                    "country"  => $head['addCountry'],
                    "zipCode"  => $head['addZipCode'],
                ],
            ],
            "items"  => $flatItems,
            "totals" => [
                "items"        => count($flatItems),
                "qty"          => $totalQty,
                "cbm"          => round($totalCbm, 4),
                "weight"       => round($totalWeight, 3),
                "extraCharges" => round($totalExtra, 2),
                "totalRent"    => round($totalRent, 2),
                "currency"     => $head['currency'],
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