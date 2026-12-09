<?php

return [

    'handle' => env('ELOQUENT_MCP_HANDLE', 'eloquent'),

    'enabled' => env('ELOQUENT_MCP_ENABLED', true),

    'connection' => env('ELOQUENT_MCP_CONNECTION'),

    'columns_default' => env('ELOQUENT_MCP_COLUMNS_DEFAULT', 'deny'),

    'max_rows' => (int) env('ELOQUENT_MCP_MAX_ROWS', 50),

    'max_string_length' => (int) env('ELOQUENT_MCP_MAX_STRING_LENGTH', 1000),

    'max_execution_ms' => env('ELOQUENT_MCP_MAX_EXECUTION_MS'),

    'log_channel' => env('ELOQUENT_MCP_LOG_CHANNEL'),

    'tenant' => env('ELOQUENT_MCP_TENANT'),

    'models' => [],

];
