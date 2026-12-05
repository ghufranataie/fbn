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
    case 'GET':    listItem();    break;
    default:
        http_response_code(405);
        header('Allow: GET, POST, PUT, DELETE, OPTIONS');
        echo json_encode(["message" => "Method Not Allowed"]);
        break;
}

function listItem(){
    global $conn, $value;
    try {
        

        if(isset($_GET['input']) && !empty($_GET['input'])){
            $stmtGetItems = $conn->prepare("SELECT i.itemID, i.itemName, i.itemDescription, i.itemUnit, i.itemQty, i.itemWeight, i.itemWeight*i.itemQty as totalWeight,
                round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000),3) as unitCBM,
                round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000)*i.itemQty,3) as totalCBM,
                i.itemHeader as receivingNo,
                p.perID, concat(p.perName, ' ', p.perLastname) as fullName,
                case when ir.itrReferalCode IS NULL or ir.itrReferalCode='' then p.perCode else ir.itrReferalCode end as customerCode
            FROM items i
            LEFT JOIN shippingItems si ON si.shiItem = i.itemID
            JOIN itemReceiving ir ON ir.itrID = i.itemHeader
            JOIN personal p ON p.perID = ir.itrCustomer
            WHERE si.shiItem IS NULL AND (
                i.itemID = :input 
                or i.itemName = :input 
                or ir.itrReferalCode = :input 
                or p.perCode = :input
                )");
            $stmtGetItems->execute([':input' => $_GET['input']]);
            $items = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($items, JSON_PRETTY_PRINT);
        
        }else{
            $stmtGetItems = $conn->prepare("SELECT i.itemID, i.itemName, i.itemDescription, i.itemUnit, i.itemQty, i.itemWeight, i.itemWeight*i.itemQty as totalWeight,
                round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000),3) as unitCBM,
                round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000)*i.itemQty,3) as totalCBM,
                i.itemHeader as receivingNo,
                p.perID, concat(p.perName, ' ', p.perLastname) as fullName,
                case when ir.itrReferalCode IS NULL or ir.itrReferalCode='' then p.perCode else ir.itrReferalCode end as customerCode
            FROM items i
            LEFT JOIN shippingItems si ON si.shiItem = i.itemID
            JOIN itemReceiving ir ON ir.itrID = i.itemHeader
            JOIN personal p ON p.perID = ir.itrCustomer
            WHERE si.shiItem IS NULL");
            $stmtGetItems->execute();
            $items = $stmtGetItems->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($items, JSON_PRETTY_PRINT);
        }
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


?>