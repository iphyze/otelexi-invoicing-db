<?php
require_once __DIR__ . '/../../includes/connection.php';
require_once __DIR__ . '/../../includes/authMiddleware.php';
require_once __DIR__ . '/../../utils/documentDeletion.php';
docDeleteRequest($conn, 'quotation', 'quotationIds');
