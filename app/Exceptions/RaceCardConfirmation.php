<?php

namespace App\Exceptions;

/** ทำต่อได้ แต่เจ้าหน้าที่ต้องยืนยันก่อน ข้อความบอกว่าทำไม และ $yes คือข้อความบนปุ่มยืนยัน */
class RaceCardConfirmation extends RaceException
{
    public function __construct(string $message, public readonly string $yes)
    {
        parent::__construct($message);
    }
}
