<?php

namespace App\Http\Resources;

class ActivityLogCollection extends PaginatedCollection
{
    public $collects = ActivityLogResource::class;
}
