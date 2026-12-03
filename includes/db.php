<?php
// Database connection - SQL Server (SSMS) database DLSU, schema PickleballData
$serverName = "cedric\SQLEXPRESS";
$connectionOptions = [
    "Database" => "DLSU",
    "Uid" => "",
    "PWD" => "",
    "CharacterSet" => "UTF-8",
    "ReturnDatesAsStrings" => true   // DATE/TIME columns come back as plain strings
];

$conn = sqlsrv_connect($serverName, $connectionOptions);
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}
