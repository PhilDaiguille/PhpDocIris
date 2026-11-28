<?php

declare(strict_types=1);

namespace App\Repository\UI\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\LanguageType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** @extends AbstractType<NewProjectInput> */
final class NewProjectType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('targetRepository', TextType::class, [
                'label' => 'Dépôt traduit',
                'help' => 'Lien GitHub ou owner/nom, ex. https://github.com/php/doc-es/issues',
                'attr' => ['placeholder' => 'https://github.com/php/doc-es/issues'],
            ])
            ->add('sourceRepository', TextType::class, ['label' => 'Dépôt source'])
            ->add('sourceLanguage', LanguageType::class, ['label' => 'Langue source', 'preferred_choices' => ['en']])
            ->add('targetLanguage', LanguageType::class, ['label' => 'Langue cible', 'placeholder' => 'Choisir…', 'preferred_choices' => ['es', 'fr', 'de', 'it', 'ja', 'pt_BR', 'ru', 'tr', 'uk', 'zh']])
            ->add('issueLabel', TextType::class, ['label' => 'Label des issues', 'required' => false, 'help' => 'Vide = toutes les issues ouvertes']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => NewProjectInput::class]);
    }
}
