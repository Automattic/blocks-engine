<?php

declare(strict_types=1);

require_once __DIR__ . '/../FixtureMatrixContract.php';
require_once __DIR__ . '/../FixtureMatrixExecutionContract.php';
require_once __DIR__ . '/../NodeTraceContract.php';
require_once __DIR__ . '/../KiwiSkippedFieldInventoryContract.php';
require_once __DIR__ . '/../ParserParityContract.php';

blocks_engine_figma_transformer_run_fixture_matrix_contract($assert);
blocks_engine_figma_transformer_run_fixture_matrix_execution_contract($assert);
blocks_engine_figma_transformer_run_node_trace_contract($assert);
blocks_engine_figma_transformer_run_kiwi_skipped_field_inventory_contract($assert);
blocks_engine_figma_transformer_run_parser_parity_contract($assert);
