<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class TicketFaq extends Model
{
    protected $fillable = ['category','question','answer','affected_asset','ticket_description','published'];
    // Use the ticket-category sequence everywhere, rather than alphabetical database order.
    public function scopeInCategoryOrder(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $categories = array_values(config('ticketing.categories', []));
        if (!$categories) return $query->orderBy('question');
        $cases = array_map(fn ($index) => 'WHEN ? THEN '.$index, array_keys($categories));
        return $query->orderByRaw('CASE category '.implode(' ', $cases).' ELSE '.count($categories).' END', $categories)->orderBy('question');
    }
    protected function casts(): array { return ['published'=>'boolean']; }
}
