<?php

use App\Models\Project;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('team-chat.user.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('wa.inbox', function ($user) {
    return $user->isAdmin() || $user->can('whatsapp.view');
});

Broadcast::channel('project.{projectId}', function ($user, $projectId) {
    if ($user->isAdmin()) {
        return true;
    }

    return Project::forUser($user)->whereKey((int) $projectId)->exists();
});
