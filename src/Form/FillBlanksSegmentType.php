<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

final class FillBlanksSegmentType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $verbatim = ['trim' => false, 'required' => false, 'empty_data' => ''];
        $builder
            ->add('kind', ChoiceType::class, [
                'label' => 'Type de segment',
                'choices' => ['Texte' => 'text', 'Trou' => 'gap'],
            ])
            ->add('gap', HiddenType::class, ['trim' => false])
            ->add('text', TextareaType::class, ['label' => 'Texte', 'attr' => ['rows' => 1]] + $verbatim)
            ->add('answer', TextType::class, ['label' => 'Réponse attendue'] + $verbatim)
            ->add('explanation', TextareaType::class, ['label' => 'Explication', 'attr' => ['rows' => 3]] + $verbatim)
            ->addModelTransformer(new CallbackTransformer(
                static fn (?array $part): array => ['kind' => isset($part['gap']) ? 'gap' : 'text'] + ($part ?? []),
                static fn (array $fields): array => 'gap' === ($fields['kind'] ?? null)
                    ? [
                        'gap' => '' !== ($fields['gap'] ?? '') ? $fields['gap'] : 'g-'.bin2hex(random_bytes(12)),
                        'answer' => $fields['answer'] ?? '',
                        'explanation' => $fields['explanation'] ?? '',
                    ]
                    : ['text' => $fields['text'] ?? ''],
            ));
    }
}
