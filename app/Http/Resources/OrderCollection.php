<?php

namespace App\Http\Resources;

class OrderCollection extends PaginatedCollection
{
    public $collects = OrderListItemResource::class;
}
