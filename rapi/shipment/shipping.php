<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once "../db.php";
require_once "../functions.php";

$db   = new Database();
$conn = $db->getConnection();
$value = new DataValues($conn);

$request_method = $_SERVER["REQUEST_METHOD"];

switch ($request_method) {
    case 'GET':    getContainer();    break;
    case 'POST':   addContainer();    break;
    case 'PUT':    updateContainer(); break;
    case 'DELETE': deleteContainer(); break;
    default:
        http_response_code(405);
        header('Allow: GET, POST, PUT, DELETE, OPTIONS');
        echo json_encode(["message" => "Method Not Allowed"]);
        break;
}

 //GET — all containers
function getContainer() {
    global $conn, $value;

    $status = trim($_GET['status'] ?? '');
    $search = trim($_GET['search'] ?? '');

    // $where  = ['1=1'];
    // $params = [];

    // // Status filter — 'pending' rows are ALWAYS included.
    // if ($status !== '' && $status !== 'all') {
    //     $allowed = ['pending', 'shipped', 'delivered'];
    //     if (!in_array($status, $allowed, true)) {
    //         http_response_code(400);
    //         echo json_encode(["msg" => "Invalid status filter"]);
    //         return;
    //     }
    //     $where[] = "(s.status = 'pending' OR s.status = :status)";
    //     $params[':status'] = $status;
    // }

    // if ($search !== '') {
    //     $where[] = '(s.containerNo LIKE :searchContainer
    //                  OR s.sequenceNo LIKE :searchSequence)';
    //     $sv = '%' . $search . '%';
    //     $params[':searchContainer'] = $sv;
    //     $params[':searchSequence']  = $sv;
    // }

    // if (!empty($_GET['containerNo'])) {
    //     $where[] = 's.containerNo LIKE :cno';
    //     $params[':cno'] = '%' . trim($_GET['containerNo']) . '%';
    // }
    // if (!empty($_GET['sequenceNo'])) {
    //     $where[] = 's.sequenceNo LIKE :seq';
    //     $params[':seq'] = '%' . trim($_GET['sequenceNo']) . '%';
    // }
    // if (!empty($_GET['from'])) {
    //     $where[] = 's.loadingDate >= :from';
    //     $params[':from'] = $_GET['from'];
    // }
    // if (!empty($_GET['to'])) {
    //     $where[] = 's.loadingDate <= :to';
    //     $params[':to'] = $_GET['to'];
    // }

    $sql = "SELECT s.*, u.usrName AS createdByName,
    count(shiID) as 'totalItems',
    sum(i.itemQty) as 'totalQuantity',
    sum(i.itemWeight) as 'totalWeight',
    sum((i.itemLength*i.itemHeight*i.itemWidth)/1000000) as 'totalCBM',
    sum(i.itemWeight)/sum((i.itemLength*i.itemHeight*i.itemWidth)/1000000) as 'weightAverage',
    sum(case when shiTotalWeightPrice > 0 then si.shiTotalWeightPrice*i.itemQty+si.shiExtraCharges else si.shiTotalCBMPrice+i.itemQty + si.shiExtraCharges end) as 'totalPrice'
    FROM shippings s
    LEFT JOIN shippingItems si ON si.shiShippingID = s.shpID
    LEFT JOIN items i ON i.itemID = si.shiItem
    LEFT JOIN users u ON u.usrID = s.shpCreatedBy
    GROUP BY s.shpID";

    $stmt = $conn->prepare($sql);
    $stmt->execute();
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_PRETTY_PRINT);
}

function addContainer() {
    global $conn, $value;

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "invalid_json"], JSON_PRETTY_PRINT);
        return;
    }

    $user         = $data['user']         ?? null;
    $portName     = $data['portName']     ?? null;
    $containerNo  = $data['containerNo']  ?? null;
    $sequenceNo   = $data['sequenceNo']   ?? null;
    $loadingDate  = $data['loadingDate']  ?? null;
    $unloadingDate= $data['unloadingDate']?? null;
    $description  = $data['description']  ?? null;
    $status       = $data['status']       ?? 'pending';

    // Validation
    if (!$user) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "missing_user"], JSON_PRETTY_PRINT);
        return;
    }
    if (!$portName || trim($portName) === '') {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "portName_required"], JSON_PRETTY_PRINT);
        return;
    }
    if (!$containerNo || trim($containerNo) === '') {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "containerNo_required"], JSON_PRETTY_PRINT);
        return;
    }
    if (!$loadingDate) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "loadingDate_required"], JSON_PRETTY_PRINT);
        return;
    }
    if (!in_array($status, ['pending', 'shipped', 'delivered'], true)) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "invalid_status"], JSON_PRETTY_PRINT);
        return;
    }

    try {
        $userResult = $value->getUserDetails($user);
        if (!$userResult) {
            echo json_encode(["msg" => "failed", "error" => "user_not_found"], JSON_PRETTY_PRINT);
            return;
        }
        $usrID = $userResult['usrID'];

        $conn->beginTransaction();

        $stmt = $conn->prepare("INSERT INTO shippings (shpPortName, shpContainerNo, shpSequenceNo, shpLoadingDate, shpUnloadingDate, shpDescription, shpCreatedBy, shpUpdatedAt, shpStatus) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([$portName, $containerNo, $sequenceNo, $loadingDate, $unloadingDate, $description, $usrID, now(), $status]);
        $newShpId = (int)$conn->lastInsertId();

        $conn->commit();

        $value->generateUserActivityLog(
            $user,
            "Shipping",
            "Created Shipping Container #$newShpId ($containerNo)"
        );

        echo json_encode([
            "msg"   => "success",
            "shpId" => $newShpId
        ], JSON_PRETTY_PRINT);

    } catch (\Throwable $th) {
        if ($conn->inTransaction()) $conn->rollBack();
        http_response_code(500);
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

function updateContainer() {
    global $conn, $value;

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "invalid_json"], JSON_PRETTY_PRINT);
        return;
    }

    $shpID        = $data['shpId'] ?? 0;
    $user         = $data['user']         ?? null;
    $portName     = $data['portName']     ?? null;
    $containerNo  = $data['containerNo']  ?? null;
    $sequenceNo   = $data['sequenceNo']   ?? null;
    $loadingDate  = $data['loadingDate']  ?? null;
    $unloadingDate= $data['unloadingDate']?? null;
    $description  = $data['description']  ?? null;
    $status       = $data['status']       ?? null;

    try {
        $conn->beginTransaction();

        $sql = "UPDATE shippings SET  shpPortName=?, shpContainerNo=?, shpSequenceNo=?, shpLoadingDate=?, shpUnloadingDate=?, shpDescription=?, shpStatus=?, shpUpdatedAt=NOW() WHERE shpID=?";
        $stmt = $conn->prepare($sql);
        $stmt->execute([$portName, $containerNo, $sequenceNo, $loadingDate, $unloadingDate, $description, $status, $shpID]);

        // check if shipping have items
        $stmtCheckItems = $conn->prepare("SELECT COUNT(*) FROM shippingItems WHERE shiShippingID = ?");
        $stmtCheckItems->execute([$shpID]);
        $itemCount = (int)$stmtCheckItems->fetchColumn();

        if( $itemCount > 0){

            $stmtPayDetails = $conn->prepare("SELECT * FROM shippingPayments WHERE sPayShipping = ?");
            $stmtPayDetails->execute([$shpID]);
            $paymentDetails = $stmtPayDetails->fetchAll(PDO::FETCH_ASSOC);

            foreach($paymentDetails as $payment){
                $trnRef = $payment['sPayTrnReference'];
                $accountNo = $payment['sPayAccountNo'];
                $narration = generateTrnNarration($shpID, $accountNo);

                $stmtUpdatePayment = $conn->prepare("UPDATE trnDetails SET trdNarration = ? WHERE trdReference = ?");
                $stmtUpdatePayment->execute([$narration, $trnRef]);
            }
        }

        $conn->commit();

        $value->generateUserActivityLog(
            $user,
            "TRPT Updated",
            "Updated shipment container #$shpID"
        );

        echo json_encode([
            "msg"   => "success",
            "shpID" => $shpID
        ], JSON_PRETTY_PRINT);

    } catch (\Throwable $th) {
        if ($conn->inTransaction()) $conn->rollBack();
        http_response_code(500);
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

function deleteContainer() {
    global $conn, $value;

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "invalid_json"], JSON_PRETTY_PRINT);
        return;
    }

    $shpId = isset($data['shpId']) ? (int)$data['shpId'] : 0;
    $user  = $data['user']  ?? null;
    $force = !empty($data['force']);

    if ($shpId <= 0) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "shpId_required"], JSON_PRETTY_PRINT);
        return;
    }
    if (!$user) {
        http_response_code(400);
        echo json_encode(["msg" => "failed", "error" => "missing_user"], JSON_PRETTY_PRINT);
        return;
    }

    try {
        // Confirm container exists
        $check = $conn->prepare("SELECT shpId, containerNo FROM shipmentTbl WHERE shpId = ? LIMIT 1");
        $check->execute([$shpId]);
        $row = $check->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            http_response_code(404);
            echo json_encode(["msg" => "failed", "error" => "container_not_found"], JSON_PRETTY_PRINT);
            return;
        }

        // Count dependent items
        $countStmt = $conn->prepare("SELECT COUNT(*) FROM shipmentItemsTbl WHERE shpId = ?");
        $countStmt->execute([$shpId]);
        $itemCount = (int)$countStmt->fetchColumn();

        if ($itemCount > 0 && !$force) {
            http_response_code(409);
            echo json_encode([
                "msg"    => "failed",
                "error"  => "container_has_items",
                "detail" => "This container has $itemCount item(s). Use force=true to delete anyway.",
                "items"  => $itemCount
            ], JSON_PRETTY_PRINT);
            return;
        }

        $conn->beginTransaction();

        if ($force && $itemCount > 0) {
            // Remove dependent item rows first
            $conn->prepare("DELETE FROM shipmentItemsTbl WHERE shpId = ?")->execute([$shpId]);
        }

        // Remove shippingPayments tied to this container
        $conn->prepare("DELETE FROM shippingPayments WHERE sPayShipping = ?")->execute([$shpId]);

        // Remove container
        $conn->prepare("DELETE FROM shipmentTbl WHERE shpId = ?")->execute([$shpId]);

        $conn->commit();

        $value->generateUserActivityLog(
            $user,
            "TRPT",
            "Deleted shipment container #$shpId ({$row['containerNo']})"
        );

        echo json_encode([
            "msg"       => "success",
            "shpId"     => $shpId,
            "forced"    => $force && $itemCount > 0,
            "itemsDeleted" => $force ? $itemCount : 0
        ], JSON_PRETTY_PRINT);

    } catch (\Throwable $th) {
        if ($conn->inTransaction()) $conn->rollBack();
        http_response_code(500);
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

function generateTrnNarration($shiID, $account){
    global $conn;
    $stmtShipping = $conn->prepare("SELECT shpContainerNo as 'Cont No', shpSequenceNo as 'Sq No' from shippings WHERE shpID = :shpID limit 1");
    $stmtShipping->execute([':shpID' => $shiID]);
    $shipping = $stmtShipping->fetch(PDO::FETCH_ASSOC);

    $shippingText = '';
    $shippingText = implode(', ', array_map(
        fn($key, $value) => "$key: $value",
        array_keys($shipping),
        $shipping
    ));

    $stmtItems = $conn->prepare("SELECT count(si.shiID) as Items, sum(i.itemQty) as Qty 
        from shippingItems si
        join items i on i.itemID = si.shiItem
        join shippingPayments sp on sp.sPayID = si.shiPayReference
        WHERE  shiShippingID = ? AND sp.sPayAccount = ?");
    $stmtItems->execute([$shiID, $account]);
    $items = $stmtItems->fetch(PDO::FETCH_ASSOC);

    $itemText = '';
    $itemText = implode(', ', array_map(
        fn($key, $value) => "$key: $value",
        array_keys($items),
        $items
    ));
    return "$shippingText, $itemText";

}
?>