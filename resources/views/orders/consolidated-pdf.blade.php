<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Consolidado de pedidos</title>
    @include('invoices.partials.document-styles')
</head>
<body>
    @include('orders.partials.consolidated-document', ['document' => $document, 'logoBase64' => $logoBase64])
</body>
</html>
