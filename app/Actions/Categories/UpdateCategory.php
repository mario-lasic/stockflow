<?php

namespace App\Actions\Categories;

use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class UpdateCategory
{
    public function handle(
        User $actor,
        Category $category,
        string $name,
    ): Category {
        $actor->refresh();
        $category->refresh();

        Gate::forUser($actor)
            ->authorize('update', $category);

        $validator = Validator::make(['name' => $name], ['name' => ['required', 'string', 'max:100', Rule::unique('categories')->ignore($category->id)]]);
        $validated = $validator->validate();

        $category->name = $validated['name'];
        $category->save();

        return $category;
    }
}
