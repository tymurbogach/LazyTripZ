import { Component, OnInit } from '@angular/core';
import { MatDialog } from '@angular/material/dialog';
import { AuthService } from '../../services/auth.service';
import { UserService } from '../../services/user.service';
import { DialogService } from '../../services/dialog.service';
import { User, Response } from '../../interfaces/response.interface';
import { DeleteAccountDialogComponent } from './delete-account-dialog/delete-account-dialog.component';
import { SpinnerComponent } from "../utilities/spinner/spinner.component";

import { MatIconModule } from '@angular/material/icon';
import { mensajeError } from '../../utils/error-mensaje';

@Component({
  selector: 'app-profile',
  standalone: true,
  imports: [SpinnerComponent, MatIconModule],
  templateUrl: './profile.component.html',
  styleUrl: './profile.component.css',
})
export class ProfileComponent implements OnInit {
  userProfile: User | undefined;
  isSidenavOpen = false;
  isLoading = false;
  isUploading = false;
  uploadError: string | null = null;
  showInitials = false;

  constructor(
    private authService: AuthService,
    private userService: UserService,
    private dialogService: DialogService,
    private dialog: MatDialog
  ) {}

  ngOnInit(): void {
    this.getProfile();
  }

  toggleSidenav() {
    this.isSidenavOpen = !this.isSidenavOpen;
  }

  closeSidenav() {
    this.isSidenavOpen = false;
  }

  getProfile(): void {
    this.isLoading = true;
    this.authService.profile().subscribe({
      next: (response: Response<User>) => {
        if (response.success) {
          this.userProfile = response.data;
        }
      },
      error: (error) => {
        console.error('Error loading profile:', error);
      },
      complete: () => {
        this.isLoading = false;
      }
    });
  }

  getUserInitials(): string {
    if (this.userProfile?.name) {
      return this.userProfile.name
        .split(' ')
        .map((n: string) => n.charAt(0))
        .join('')
        .toUpperCase()
        .slice(0, 2);
    }
    return this.userProfile?.email?.charAt(0).toUpperCase() || 'U';
  }

  onFileSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    if (input.files?.length) {
      const file = input.files[0];
      
      // Validate file type
      if (!file.type.startsWith('image/')) {
        this.uploadError = 'Por favor selecciona una imagen válida';
        return;
      }

      // Validate file size (max 5MB)
      if (file.size > 5 * 1024 * 1024) {
        this.uploadError = 'La imagen no debe superar los 5MB';
        return;
      }

      this.uploadError = null;
      this.isUploading = true;

      this.authService.updateAvatar(file).subscribe({
        next: (response) => {
          if (response.success) {
            this.userProfile = response.data;
          }
        },
        error: (error) => {
          console.error('Error uploading avatar:', error);
          this.uploadError = 'Error al subir la imagen. Por favor intenta de nuevo.';
        },
        complete: () => {
          this.isUploading = false;
        }
      });
    }
  }

  handleImageError() {
    this.showInitials = true;
  }

  // Las cuentas que aún deben fijar contraseña no la conocen: el diálogo
  // omite el campo de contraseña actual en ese caso.
  private requiresCurrentPassword(): boolean {
    return !this.userProfile?.must_set_password;
  }

  // Extrae el primer mensaje de validación del 422 para mostrarlo tal cual.
  private mensajeError(err: { error?: { message?: string; data?: unknown } }, defecto: string): string {
    return mensajeError(err, defecto);
  }

  cambiarPassword(): void {
    this.dialogService.changePassword({ requireCurrentPassword: this.requiresCurrentPassword() }).then((respuesta) => {
      if (!respuesta?.success || !respuesta.data) {
        return;
      }
      this.authService.changePassword(respuesta.data.password, respuesta.data.confirmation, respuesta.data.currentPassword).subscribe({
        next: (response: Response<User>) => {
          if (response.success) {
            this.dialogService.success('Contraseña cambiada');
            this.getProfile();
          }
        },
        error: (err) => {
          this.dialogService.error(this.mensajeError(err, 'Error al cambiar la contraseña'));
        }
      });
    });
  }

  cambiarEmail(): void {
    this.dialogService.changeEmail({ requireCurrentPassword: this.requiresCurrentPassword() }).then((respuesta) => {
      if (!respuesta?.success || !respuesta.data) {
        return;
      }
      this.userService.changeEmail(respuesta.data.email, respuesta.data.currentPassword).subscribe({
        next: (response: Response<User>) => {
          if (response.success) {
            this.userProfile = response.data;
            this.dialogService.success('Email actualizado');
          }
        },
        error: (err) => {
          this.dialogService.error(this.mensajeError(err, 'Error al cambiar el email'));
        }
      });
    });
  }

  // Abre el diálogo de borrado de cuenta: decisiones por viaje,
  // confirmación explícita y contraseña actual. Al borrar, el diálogo
  // limpia la sesión igual que un logout.
  borrarCuenta(): void {
    this.dialog.open(DeleteAccountDialogComponent, {
      width: '560px',
      disableClose: true,
    });
  }
}
