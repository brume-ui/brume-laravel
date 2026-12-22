<?php

return [
    // Row button that opens a HasDetail resource's detail page.
    'view' => '查看',
    'quick_create' => '快速新增',
    // Label of the applied-search chip.
    'search' => '搜索',
    'endpoint_unavailable' => '这个列表没有提供这项功能。',
    // An id in an action request or a cell URL that cannot be a key of the grid's model.
    'invalid_id' => 'id 的格式不正确：只能是这个列表的数据编号。',
    // Label of the applied-scope chip.
    'scope' => '范围',
    // Between the labels of several chosen options on a chip.
    'separator' => '、',
    // Operators of a condition-group filter; the chip reads "{operator} {value}".
    'operators' => [
        'equal' => '=',
        'notEqual' => '≠',
        'gt' => '>',
        'lt' => '<',
        'ngt' => '≤',
        'nlt' => '≥',
        'like' => '包含',
        'ilike' => '包含',
        'startWith' => '开头是',
        'endWith' => '结尾是',
    ],
    'action' => [
        // Default toast after an action that returns no Feedback.
        'done' => '已完成「:label」',
        'not_found' => '找不到要操作的数据，可能已经删除，或不在这个列表里。',
        'forbidden' => '这条数据不能执行这项操作。',
        'too_many' => '一次最多只能操作 :max 条。',
    ],
    // The export endpoint (Grid::exportable()).
    'export' => [
        'too_many' => '一次最多只能导出 :max 条。',
        // The last row of a file whose export failed part way.
        'interrupted' => '导出中断：:message',
        'interrupted_generic' => '导出中断，文件只有前面的数据。请再导出一次，或联系管理员。',
    ],
    // The inline-edit (cell) endpoint.
    'cell' => [
        'not_editable' => '这个字段不能直接编辑。',
        'not_found' => '找不到这条数据，可能已经删除，或不在这个列表里。',
        'not_text' => ':attribute 必须是文本。',
    ],
    // Grid::deletable(). {count} stays as is: the page fills it in.
    'delete' => [
        'label' => '删除',
        'confirm_row' => '删除这条数据？',
        'confirm_row_description' => '删除后无法恢复。',
        'confirm_batch' => '删除所选的 {count} 条数据？',
        'confirm_batch_label' => '删除 {count} 条',
        'done' => '已删除 :count 条',
        'partial' => '已删除 :count 条，另外 :kept 条没有删除。',
        'none' => '没有删除任何数据。',
    ],
    // The reorder endpoint (Grid::orderable()).
    'reorder' => [
        'too_many' => '项目太多，无法一次调整顺序。',
        'conflict' => '项目已经变动，请刷新后再调整顺序。',
        'both_anchors' => '只能指定 before 或 after 其中一个。',
        'parent' => '这个列表不是树状结构，移动时不能指定 parent。',
        'self' => '不能把项目移到自己的前面或后面。',
        'ids' => 'ids 必须是这个列表的数据编号列表。',
        'tree_parent' => '树状列表移动时必须指定 parent（移到最上层时为 null）。',
        'descendant' => '不能把项目移到自己或自己的子项下面。',
        'max_depth' => '最多只能有 :max 层。',
        'tree_list' => '树状列表一次只能移动一个项目，不能整批保存顺序。',
    ],
    // Grid::treeView().
    'tree' => [
        'add_child' => '新增子项',
    ],
    // A switch column shown read-only (the user may not edit it), without its own labels.
    'switch' => [
        'on' => '开启',
        'off' => '关闭',
    ],
];
