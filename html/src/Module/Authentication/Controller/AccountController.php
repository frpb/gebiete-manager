<?php

namespace App\Module\Authentication\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AccountController extends AbstractController
{
    #[Route('/account', name: 'app_authentication_account', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('authentication/account.html.twig');
    }
}