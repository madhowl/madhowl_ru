<?php

namespace App\Core\Interfaces;

interface MapperInterfaces
{
    public function save(Article $article): void
    {
        // insert или update по наличию $article->id, внутри — подготовленные выражения PDO
    }

    public function count():void

    public function delete(Article $article): void


}
