<?php

namespace App\Http\Resources;

class CustomerCollection extends PaginatedCollection
{
    public $collects = CustomerResource::class;
}
