<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\UserDataImport;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;

final class UserDataImportFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Export file',
                'attr' => ['accept' => '.json,application/json'],
                'constraints' => [
                    new NotBlank(message: 'Please choose an export file.'),
                    new File(
                        maxSize: '10M',
                        extensions: ['json'],
                        extensionsMessage: 'Please upload a JSON file exported from Thalassa.',
                        mimeTypesMessage: 'Please upload a JSON file exported from Thalassa.',
                    ),
                ],
            ])
            ->add('currentPassword', PasswordType::class, [
                'label' => 'Current password',
                'attr' => ['autocomplete' => 'current-password'],
                'help' => 'The import restores the email, username and password from the file.',
                'constraints' => [
                    new NotBlank(message: 'Enter your current password to confirm the import.'),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => UserDataImport::class,
        ]);
    }
}
