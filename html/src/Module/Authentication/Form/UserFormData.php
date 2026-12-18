<?php

namespace App\Module\Authentication\Form;

use App\Module\Authentication\Entity\Role;

final class UserFormData
{
    public ?string $email = null;

    public ?string $plainPassword = null;

    /** @var list<Role> */
    public array $roles = [];
}
