<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class TicketFaq extends Model
{
    protected $fillable = ['category','question','answer','affected_asset','ticket_description','published'];
    protected function casts(): array { return ['published'=>'boolean']; }
}
