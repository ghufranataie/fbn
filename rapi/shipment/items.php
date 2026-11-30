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
    case 'GET':    getItem();    break;
    case 'POST':   addItem();    break;
    case 'PUT':    updateItem(); break;
    case 'DELETE': deleteItem(); break;
    default:
        http_response_code(405);
        header('Allow: GET, POST, PUT, DELETE, OPTIONS');
        echo json_encode(["message" => "Method Not Allowed"]);
        break;
}


function getItem(){
    global $conn, $value;

    try {
        $sql = "SELECT itemID, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, itemCategory, itemQty, itemQtyPerPeice, itemStorage, 
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000),4) as CBM,
            round(((i.itemLength*i.itemHeight*i.itemWidth)/1000000) * i.itemQty,4) as 'Total CBM', 
            case when itemReferalCode is NULL then p.perCode else i.itemReferalCode end as 'Customer Code',
            CONCAT(p.perName, ' ', p.perLastName) as 'Full Name',
            s.stgName as Godown
            from items i
            join personal p on p.perID = i.itemBelongTo
            join storages s on s.stgID = i.itemStorage";
        $stmt = $conn->prepare($sql);
        $stmt->execute();
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_PRETTY_PRINT);
    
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

// function addItem(){
//     global $conn, $value;
//     $data = json_decode(file_get_contents("php://input"), true);

//     $ID = $data['itemID'];
//     $personal = $data['itemBelongTo'];
//     $Name = $data[''];
//     $description = $data[''];
//     $unit = $data[''];
//     $lenght = $data[''];
//     $height = $data[''];
//     $width = $data[''];
//     $cbmUnit = $data[''];
//     $weight = $data[''];
//     $category = $data[''];
//     $qty = $data[''];
//     $qtyPerPeice = $data[''];
//     $storage = $data[''];

//     try {
//         $conn->beginTransaction();
//         $stmtAddItem = $conn->prepare("INSERT into items (itemBelongTo, itemReferalCode, itemName, itemDescription, itemUnit, itemLength, itemHeight, itemWidth, itemWeight, 
//         itemCategory, itemQty, itemQtyPerPeice, itemStorage, itemEntryDate, itemUpdatedAt) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
//         $stmtE

//     } catch (\Throwable $th) {
//         //throw $th;
//         echo json_encode([
//             'msg'   => 'failed',
//             'error' => $th->getMessage(),
//             'line'  => $th->getLine(),
//             'file'  => $th->getFile(),
//         ], JSON_PRETTY_PRINT);
//     }


// }



?>