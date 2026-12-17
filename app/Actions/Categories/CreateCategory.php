<?php

namespace App\Actions\Categories;

use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class CreateCategory
{
    public function handle(
        User $actor,
        string $name,
    ): Category {
        $actor->refresh();

        Gate::forUser($actor)->authorize('create', Category::class);

        $validator = Validator::make(['name' => $name], ['name' => 'required|string|max:100|unique:categories']);
        $validated = $validator->validate();

        $category = new Category;
        $category->name = $validated['name'];

        $category->save();

        return $category;
    }
}
