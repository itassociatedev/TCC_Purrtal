<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Department extends Model
{
    use \App\Models\Concerns\CachesAllRows;

    protected $fillable = ['name'];

    public function positions()
    {
        return $this->hasMany(Position::class);
    }

    public function users(){
        return $this->hasMany(User::class);
    }
}
