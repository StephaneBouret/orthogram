<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;

final class FillBlanksSentenceType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('id', HiddenType::class, [
                'trim' => false,
                'empty_data' => static fn (): string => 's-'.bin2hex(random_bytes(12)),
            ])
            ->add('segments', CollectionType::class, [
                'entry_type' => FillBlanksSegmentType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'keep_as_list' => true,
                'prototype_name' => '__part__',
            ]);
    }
}
