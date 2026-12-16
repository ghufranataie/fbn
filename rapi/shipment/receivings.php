<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once "../db.php";
require_once "../functions.php";

$db = new Database();
$conn = $db->getConnection();
$value = new DataValues($conn);

$request_method = $_SERVER["REQUEST_METHOD"];

switch ($request_method) {
    case 'GET':    getReceiving();    break;
    case 'POST':   addReceiving();    break;
    case 'PUT':    updateReceiving(); break;
    case 'DELETE': deleteReceiving(); break;
    default:
        http_response_code(405);
        header('Allow: GET, POST, PUT, DELETE, OPTIONS');
        echo json_encode(["message" => "Method Not Allowed"]);
        break;
}

function getReceiving(){
    global $conn, $value;
    try {
        $stmt = $conn->prepare("SELECT itrID as receivingNo, p.perID, concat(p.perName, ' ', p.perLastName) as fullName,
            case when itrReferalCode is null or itrReferalCode ='' then p.perCode else itrReferalCode end as customerCode,
            ir.itrRemarks,
            sum(i.itemQty) as totalQty,
            round(sum((i.itemLength*i.itemHeight*i.itemWidth)/1000000)*sum(i.itemQty),3) as totalCBM,
            sum(i.itemWeight*i.itemQty) as totalWeight
            from itemReceiving ir
            join items i on i.itemHeader = ir.itrID
            join personal p on p.perID = ir.itrCustomer
            group by itrID, p.perID, p.perName, p.perLastName, itrReferalCode
            order by itrID desc");
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode($result, JSON_PRETTY_PRINT);
    } catch (\Throwable $th) {
        //throw $th;
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

function deleteReceiving(){
    global $conn, $value;
    try {
        $data = json_decode(file_get_contents("php://input"), true);
        $receivingNo = $data['receivingNo'] ?? null;

        if (!$receivingNo) {
            http_response_code(400);
            echo json_encode(["msg" => "missing ID", "content" => "Receiving number is required"]);
            return;
        }

        // Check if there are items associated with the shipping container
        $stmtCheckItems = $conn->prepare("SELECT COUNT(*) FROM shippingItems si
            join items i on i.itemID = si.shiItem
            WHERE i.itemHeader = :receivingNo and si.shiShippingID is not null");
        $stmtCheckItems->bindParam(':receivingNo', $receivingNo);
        $stmtCheckItems->execute();
        $itemInShipping = $stmtCheckItems->fetchColumn();

        if ($itemInShipping > 0) {
            http_response_code(400);
            echo json_encode(["msg" => "onboard", "content" => "One or more Items are in a shipping container and cannot be deleted"]);
            return;
        }

        // Delete shipping items associated with the receiving
        $stmtDeleteShippingItems = $conn->prepare("DELETE FROM shippingItems WHERE shiItem IN (SELECT itemID FROM items WHERE itemHeader = :receivingNo)");
        $stmtDeleteShippingItems->bindParam(':receivingNo', $receivingNo);
        $stmtDeleteShippingItems->execute();

        // Delete items associated with the receiving
        $stmtItems = $conn->prepare("DELETE FROM items WHERE itemHeader = :receivingNo");
        $stmtItems->bindParam(':receivingNo', $receivingNo);
        $stmtItems->execute();

        // Delete the receiving record
        $stmtReceiving = $conn->prepare("DELETE FROM itemReceiving WHERE itrID = :receivingNo");
        $stmtReceiving->bindParam(':receivingNo', $receivingNo);
        $stmtReceiving->execute();

        echo json_encode(["msg" => "success", "content" => "Receiving and associated items deleted successfully"]);
    } catch (\Throwable $th) {
        echo json_encode([
            'msg'   => 'failed',
            'error' => $th->getMessage(),
            'line'  => $th->getLine(),
            'file'  => $th->getFile(),
        ], JSON_PRETTY_PRINT);
    }
}

?>