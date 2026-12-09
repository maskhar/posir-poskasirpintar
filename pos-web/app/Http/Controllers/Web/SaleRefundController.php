<?php

namespace App\Http\Controllers\Web;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SaleRefundController
{
    public function store(Request $request): never
    {
        throw new HttpException(410, 'Pembuatan refund baru sudah dinonaktifkan. Gunakan Void transaksi dengan audit persetujuan.');
    }
}
