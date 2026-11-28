<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class TrainingController extends AbstractController
{
    #[Route('/entrainement', name: 'app_training_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('training/index.html.twig');
    }
}
