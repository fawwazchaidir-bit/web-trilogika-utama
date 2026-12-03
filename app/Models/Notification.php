<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use HasFactory;

    /**
     * status (unread/read) diatur di sisi server, bukan lewat mass assignment.
     */
    protected $fillable = ['title', 'type', 'content', 'link'];
    
}
