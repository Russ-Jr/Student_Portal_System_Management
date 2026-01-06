<?php
$servername = "localhost";
$username = "ndasphilsinc";
$password = "%aa}gX)ig=Yh";
$database = "ndasphilsinc_slimmersworld_db"; 
$port = 3306;

// Create connection
$conn = mysqli_connect($servername, $username, $password, $database, $port);

// $servername = "localhost";
// $username = "root";
// $password = "ndas123";
// $database = "webtest1"; 
// $port = 3306;

// // Create connection
// $conn = mysqli_connect($servername, $username, $password, $database, $port);


if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}

?>