import { Component, OnInit } from '@angular/core';
import { ActivatedRoute, NavigationEnd, Router, RouterModule, RouterOutlet } from '@angular/router';
import { HeaderComponent } from './components/header/header.component';
import { filter } from 'rxjs';

@Component({
  selector: 'app-root',
  imports: [RouterModule, RouterOutlet, HeaderComponent],
  templateUrl: './app.component.html',
  styleUrl: './app.component.css',
})
export class AppComponent implements OnInit {
  title = 'LazyTripZ';

  isSidenavOpen = false;

  showLayout = true;
  

  toggleSidenav() {
    this.isSidenavOpen = !this.isSidenavOpen;
  }

  closeSidenav() {
    this.isSidenavOpen = false;
  }

  constructor(private router: Router, private route: ActivatedRoute) {}

  ngOnInit(): void {
    this.updateLayout(this.router.url);
    this.router.events.pipe(
      filter(e => e instanceof NavigationEnd)
    ).subscribe(() => {
      this.updateLayout(this.router.url);
    });
  }

  private updateLayout(url: string): void {
    // Definir rutas donde no mostrar header/sidebar
    const path = url.split(/[?#]/)[0];
    this.showLayout = !(
      path === '/privacy' ||
      path.startsWith('/privacy/') ||
      path.startsWith('/auth')
    );
  }
}
