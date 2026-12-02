<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\TrainingExerciseRepository;
use App\Security\Voter\CourseVoter;
use App\Services\FillBlanksPlayer;
use App\Services\TrainingExerciseSubmission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class TrainingController extends AbstractController
{
    #[Route('/entrainement', name: 'app_training_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('training/index.html.twig');
    }

    #[Route('/entrainement/resultats', name: 'app_training_results', methods: ['GET'])]
    public function results(#[CurrentUser] User $user, TrainingExerciseRepository $exercises): Response
    {
        return $this->render('training/results.html.twig', ['modules' => $exercises->resultModules($user)],
            new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/entrainement/resultats/modules/{id}', name: 'app_training_results_module', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function resultsModule(string $id, #[CurrentUser] User $user, TrainingExerciseRepository $exercises): Response
    {
        $module = $exercises->moduleResults($user, $id) ?? throw $this->createNotFoundException('Module introuvable.');

        return $this->render('training/results.html.twig', ['module' => $module, 'sectionId' => $id],
            new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/entrainement/exercices', name: 'app_training_exercises', methods: ['GET'])]
    public function exercises(TrainingExerciseRepository $exercises): Response
    {
        return $this->render('training/exercises.html.twig', ['sections' => $exercises->publishedModules()]);
    }

    #[Route('/entrainement/exercices/modules/{id}', name: 'app_training_exercises_module', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function module(string $id, #[CurrentUser] User $user, TrainingExerciseRepository $exercises): Response
    {
        $rows = $exercises->publishedTitles($id, $user);
        if ([] === $rows) {
            throw $this->createNotFoundException('Module introuvable.');
        }

        return $this->render('training/exercises.html.twig', [
            'sectionName' => $rows[0]['sectionName'],
            'exercises' => $rows,
        ], new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/entrainement/exercices/{id}', name: 'app_training_exercise', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function exercise(
        string $id,
        Request $request,
        #[CurrentUser] User $user,
        TrainingExerciseRepository $exercises,
        FillBlanksPlayer $player,
        TrainingExerciseSubmission $submissions,
    ): Response {
        $exercise = $exercises->publishedExercise($id) ?? throw $this->createNotFoundException('Exercice introuvable.');
        $worksheet = $player->worksheet($exercise->getSentences());
        $builder = $this->createFormBuilder(null, [
            'csrf_token_id' => 'training_exercise_'.$id,
            // Removed gaps from an older form must reach the version check.
            'allow_extra_fields' => true,
            'action' => $this->generateUrl('app_training_exercise', ['id' => $id]),
        ]);
        $builder->add('submission', HiddenType::class, [
            'mapped' => false,
            'data' => $request->isMethod('GET') ? $submissions->open($user, $exercise) : null,
        ]);
        foreach ($worksheet as $sentence) {
            foreach ($sentence as $part) {
                if (isset($part['field'])) {
                    $builder->add($part['field'], TextType::class, ['required' => false, 'trim' => false]);
                }
            }
        }
        $form = $builder->getForm()->handleRequest($request);
        $view = [
            'id' => $id, 'title' => $exercise->getTitle(), 'instruction' => $exercise->getInstruction(),
            'section' => $exercise->getSection(),
        ];
        $response = new Response(headers: ['Cache-Control' => 'private, no-store']);
        if ($request->isMethod('POST')) {
            if (!$form->isSubmitted() || !$form->isValid()) {
                throw $this->createAccessDeniedException('Formulaire invalide. Rouvrez l’exercice pour réessayer.');
            }
            try {
                $view['result'] = $submissions->submit($user, $id, $form->get('submission')->getData() ?? '', $form->getData());
            } catch (ConflictHttpException $conflict) {
                $view['notice'] = $conflict->getMessage();
                $response->setStatusCode(Response::HTTP_CONFLICT);

                return $this->render('training/exercise.html.twig', $view, $response);
            }
            $course = $exercise->getRevisionCourse();
            if ($course?->isPublished() && $this->isGranted(CourseVoter::VIEW, $course)) {
                $view['courseUrl'] = $this->generateUrl('app_course_show', [
                    'programSlug' => $course->getSection()?->getProgram()?->getSlug(),
                    'sectionSlug' => $course->getSection()?->getSlug(), 'courseSlug' => $course->getSlug(),
                ]);
            }
        } else {
            $view += ['sentences' => $worksheet, 'form' => $form->createView()];
        }

        $view['neighbors'] = $exercises->publishedNeighbors($exercise);

        return $this->render('training/exercise.html.twig', $view, $response);
    }
}
