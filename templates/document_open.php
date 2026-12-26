<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo e($documentTitle); ?></title>
    <link rel="stylesheet" href="<?php echo e(asset_url('assets/css/base.css')); ?>">
    <link rel="stylesheet" href="<?php echo e(asset_url('assets/css/document.css')); ?>">
</head>
<body>
<nav class="doc-tools" aria-label="Document"><button type="button" onclick="window.print()">Print or save as PDF</button></nav>
<main class="doc-page">
