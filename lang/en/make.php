<?php

return [
    'invalid_name' => 'The name ":name" is not valid. Use letters, for example Order or Shop/Order.',
    'no_model' => 'Model :model was not found. Pass the full Eloquent model class with --model.',
    'no_table' => 'Table :table (:model) does not exist. Run the migrations first.',
    'exists' => ':path already exists. Review --diff. Only a controller can be replaced with --force.',
    'created' => 'Created :path.',
    'route_added' => 'Added to :path: :line',
    'route_exists' => ':path already has a route for :class or the URI :uri; nothing was added.',
    'route_manual' => ':path could not be changed automatically. Add these lines yourself: :lines',
    'no_routes' => ':path was not found. Add the route yourself: :lines',
    'next_menu' => 'Add the new page to the menu at 系統管理 → 選單; its permission appears under 角色 automatically.',
    'next_review' => 'The fields are guessed from the table. Check their types, required flags and labels.',
    'todo_json' => 'This is a JSON column: switch to a field such as keyValue, list or repeater before enabling it (a textarea would store the data as a string). On a NOT NULL column, creating records fails until it is enabled.',
    'todo_password' => 'The password column is NOT NULL: a new record needs a password, or make the column nullable.',
    'yes' => 'Yes',
    'no' => 'No',
];
